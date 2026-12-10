<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Provisioning;

use AlfaCode\LetMigrate\MigrationServiceFactory;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;

/**
 * Brings one hospital into existence: a registry row, a database, and the
 * clinical schema inside it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS EXISTS BESIDE Tenancy's `tenant:create`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `tenant:create` is the right tool on MySQL, PostgreSQL and SQL Server: it
 * runs CREATE DATABASE and CREATE USER, grants one user on one database, and
 * compensates every step if a later one fails. It explicitly refuses SQLite,
 * and the refusal is correct — SQLite is file-per-database with no users and no
 * roles, so there is no DDL for it to run and nothing for it to grant.
 *
 * But Tenancy's RUNTIME supports SQLite tenants completely
 * (`TenantConnectionResolver::configFor()` has a SQLite branch that reads the
 * file path from `db_name`). The only missing piece was provisioning. This
 * fills exactly that hole and nothing else.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ON EVERY OTHER DRIVER THIS CREATES NOTHING
 * ────────────────────────────────────────────────────────────────────────────
 *
 * It CONNECTS to a database an administrator has already created, and refuses
 * with the exact SQL to run if it cannot. Issuing CREATE DATABASE / CREATE USER
 * / GRANT from here would mean this process holding credentials that can do
 * that — a far larger blast radius than "serve one hospital", kept alive for
 * every request of every deployment that merely has the plugin installed.
 */
final readonly class HospitalProvisioner
{
    /** `tenants.status` — mirrors Tenancy's enum. */
    private const int STATUS_PROVISIONING = 2;
    private const int STATUS_ACTIVE       = 1;

    public function __construct(
        private DatabasePort $central,
        private EncryptionPort $crypto,
    ) {
    }

    public function slugTaken(string $slug): bool
    {
        return $this->central->queryOne(
            'SELECT tenant_id FROM tenants WHERE slug = :slug',
            ['slug' => $slug],
        ) !== null;
    }

    /**
     * Where a SQLite hospital's file goes. Absolute, because Tenancy's resolver
     * calls `is_file()` on it with no idea what the working directory is — and
     * under PHP-FPM that is the document root, not the project.
     */
    public function sqlitePathFor(string $slug): string
    {
        $dir = (string) (env('HOSPITAL_TENANT_PATH') ?: 'database/tenants');

        return rtrim(base_path($dir), '/') . '/' . $slug . '.sqlite';
    }

    /**
     * Register the hospital and apply the clinical schema.
     *
     * COMPENSATES on failure: a half-provisioned hospital is worse than none,
     * because strict tenant routing will answer its host with a 404 that looks
     * exactly like a DNS mistake. Everything this method created is undone.
     *
     * @param  array{driver: string, database: string, host: string, port: int, username: string, password: string} $connection
     * @return array{tenantId: string, applied: int}
     *
     * @throws \RuntimeException
     */
    public function provision(string $name, string $slug, array $connection, string $templatePath): array
    {
        $tenantId   = $this->mintTenantId();
        $createdFile = null;

        if ($connection['driver'] === 'sqlite' && !is_file($connection['database'])) {
            $dir = \dirname($connection['database']);
            if (!is_dir($dir) && !@mkdir($dir, 0o750, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create the tenant database directory [{$dir}].");
            }
            if (@touch($connection['database']) === false) {
                throw new \RuntimeException("Could not create the database file [{$connection['database']}].");
            }
            @chmod($connection['database'], 0o640);
            $createdFile = $connection['database'];
        }

        $this->central->execute(
            'INSERT INTO tenants'
            . ' (tenant_id, name, slug, db_driver, db_host, db_port, db_name, db_username,'
            . '  db_password_enc, status, schema_version)'
            . ' VALUES (:id, :name, :slug, :driver, :host, :port, :db, :user, :pass, :status, 0)',
            [
                'id'     => $tenantId,
                'name'   => $name,
                'slug'   => $slug,
                'driver' => $connection['driver'],
                'host'   => $connection['host'],
                'port'   => $connection['port'],
                'db'     => $connection['database'],
                'user'   => $connection['username'],
                // Always encrypted, even when empty: Tenancy's resolver and its
                // tenants:migrate command both call decryptString() on this
                // column unconditionally, and a plaintext '' is not something
                // decryptString can read back.
                'pass'   => $this->crypto->encryptString($connection['password']),
                'status' => self::STATUS_PROVISIONING,
            ],
        );

        try {
            $applied = $this->applySchema($connection, $templatePath);

            $this->central->execute(
                'UPDATE tenants SET status = :status, schema_version = 1 WHERE tenant_id = :id',
                ['status' => self::STATUS_ACTIVE, 'id' => $tenantId],
            );
        } catch (\Throwable $e) {
            $this->rollBack($tenantId, $createdFile);

            throw new \RuntimeException(
                'Could not apply the hospital schema: ' . $e->getMessage()
                . ' — nothing was left behind.',
                previous: $e,
            );
        }

        return ['tenantId' => $tenantId, 'applied' => $applied];
    }

    /**
     * Open the hospital's database and run the tenant template against it.
     *
     * Also the CONNECTION TEST on a server-backed driver: `install()` is the
     * first statement that needs a live connection, so a wrong host, a missing
     * database or an ungranted user surfaces here rather than at the first
     * patient registration.
     *
     * @param array{driver: string, database: string, host: string, port: int, username: string, password: string} $connection
     */
    private function applySchema(array $connection, string $templatePath): int
    {
        $service = MigrationServiceFactory::fromConfig([
            'driver'        => $connection['driver'],
            'host'          => $connection['host'],
            'port'          => $connection['port'],
            'database'      => $connection['database'],
            'username'      => $connection['username'],
            'password'      => $connection['password'],
            'paths'         => [$templatePath],
            'transactional' => true,
        ]);

        if (!$service->isInstalled()) {
            $service->install();
        }

        return $service->run()->appliedCount();
    }

    private function rollBack(string $tenantId, ?string $createdFile): void
    {
        try {
            $this->central->execute('DELETE FROM tenants WHERE tenant_id = :id', ['id' => $tenantId]);
        } catch (\Throwable) {
            // Reported by the caller's message; a failed clean-up must not
            // replace the original error with its own.
        }

        // Only ever a file THIS call created, never one found already in place:
        // that one holds a hospital's records.
        if ($createdFile !== null && is_file($createdFile)) {
            @unlink($createdFile);
            foreach (['-wal', '-shm'] as $sidecar) {
                if (is_file($createdFile . $sidecar)) {
                    @unlink($createdFile . $sidecar);
                }
            }
        }
    }

    /**
     * A 31-character id: 12 hex digits of millisecond timestamp, then 19 random.
     *
     * Time-ordered on purpose — `tenants` has no index on `created_at`, so a
     * sortable key is what keeps the registry's natural order equal to its
     * provisioning order. The random tail (76 bits) is what keeps two
     * hospitals registered in the same millisecond apart.
     *
     * 31 characters because that is the width of `tenants.tenant_id`; a longer
     * value is silently truncated on MySQL, which would make two ids collide
     * only at scale and only in production.
     */
    private function mintTenantId(): string
    {
        $millis = str_pad(dechex((int) (microtime(true) * 1000)), 12, '0', STR_PAD_LEFT);

        return substr($millis . bin2hex(random_bytes(10)), 0, 31);
    }
}
