<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\HospitalPlatform\API\Contracts\HospitalProvisioningContract;
use Plugins\HospitalPlatform\Infrastructure\Provisioning\HospitalProvisioner;
use Plugins\Tenancy\API\Contracts\TenantHostServiceContract;

/**
 * The provisioning path the control-plane console drives.
 *
 * Validation lives here rather than in the controller, because `hospital:add`
 * and the console must refuse the same inputs. A slug the CLI rejects and the
 * web form accepts is how a hospital ends up with a hostname nothing can route.
 */
final readonly class HospitalProvisioning implements HospitalProvisioningContract
{
    /** `tenant_hosts.status` — mirrors Tenancy's enum (1 = Verified). */
    private const int HOST_VERIFIED = 1;

    public function __construct(
        private DatabasePort $central,
        private HospitalProvisioner $provisioner,
        private TenantHostServiceContract $hosts,
    ) {
    }

    public function provision(string $name, string $slug, array $connection): array
    {
        $name = trim($name);
        $slug = strtolower(trim($slug));

        if ($name === '') {
            throw new \DomainException('The hospital needs a name.');
        }

        // Same rule as AddHospitalCommand. It is not cosmetic: the slug becomes
        // a hostname label and a database file name.
        if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
            throw new \DomainException(
                'The id may contain only lower-case letters, digits and hyphens.',
            );
        }

        if (\strlen($slug) > 63) {
            throw new \DomainException('The id must be 63 characters or fewer, so it can be a hostname label.');
        }

        $driver = match (strtolower(trim($connection['driver'] ?? ''))) {
            'sqlite', 'sqlite3'               => 'sqlite',
            'mysql', 'mariadb'                => 'mysql',
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'sqlsrv', 'mssql', 'sqlserver'    => 'sqlsrv',
            default                           => throw new \DomainException(
                'Unsupported database driver — choose sqlite, mysql, pgsql or sqlsrv.',
            ),
        };

        if ($this->provisioner->slugTaken($slug)) {
            throw new \DomainException("A hospital with the id [{$slug}] is already registered.");
        }

        $template = base_path('database/tenant-template');

        if (!is_dir($template)) {
            throw new \RuntimeException(
                "No clinical schema template at [{$template}] — the Hospital plugin is not installed.",
            );
        }

        if ($driver === 'sqlite') {
            $database = $this->provisioner->sqlitePathFor($slug);

            // A file already there with no hospital registered against it holds
            // somebody's records. Refuse rather than migrate into it.
            if (is_file($database)) {
                throw new \DomainException(
                    'A database file for that id already exists but no hospital is registered against it. '
                    . 'Move it aside deliberately, or choose another id.',
                );
            }

            $resolved = [
                'driver'   => 'sqlite',
                'database' => $database,
                'host'     => '',
                'port'     => 0,
                'username' => '',
                'password' => '',
            ];
        } else {
            $database = trim($connection['database'] ?? '');

            if ($database === '') {
                throw new \DomainException(
                    'On ' . $driver . ' the database must already exist — give its name.',
                );
            }

            $resolved = [
                'driver'   => $driver,
                'database' => $database,
                'host'     => trim($connection['host'] ?? '') ?: '127.0.0.1',
                'port'     => (int) ($connection['port'] ?? 0) ?: self::defaultPort($driver),
                'username' => trim($connection['username'] ?? ''),
                'password' => (string) ($connection['password'] ?? ''),
            ];
        }

        $result = $this->provisioner->provision($name, $slug, $resolved, $template);

        return [
            'tenantId' => $result['tenantId'],
            'applied'  => $result['applied'],
            'database' => $resolved['database'],
        ];
    }

    public function registerHost(string $tenantId, string $hostname): void
    {
        $hostname = strtolower(trim($hostname));

        if ($hostname === '') {
            throw new \DomainException('The hostname is required.');
        }

        try {
            // add() is what enforces the hostname grammar, the uniqueness rule
            // and the per-tenant quota, so it runs even though the DNS
            // challenge it mints is then skipped.
            $this->hosts->add($tenantId, $hostname);
        } catch (\Throwable $e) {
            throw new \DomainException($e->getMessage(), previous: $e);
        }

        $hostId = $this->hostIdFor($tenantId, $hostname);

        if ($hostId === null) {
            throw new \RuntimeException('The host row vanished immediately after it was written.');
        }

        // Force-verified, exactly as `tenant:host:add --verified` does it: this
        // console is the authority that the operator controls the host, and a
        // DNS TXT challenge against a .local name could never pass anyway.
        // Tenancy publishes no contract method for this, so the UPDATE mirrors
        // its own command rather than inventing a second meaning for verified.
        $this->central->execute(
            'UPDATE tenant_hosts SET status = :s, verified_at = :at WHERE host_id = :id',
            [
                's'  => self::HOST_VERIFIED,
                'at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'id' => $hostId,
            ],
        );

        $this->hosts->makePrimary($tenantId, $hostId);
    }

    private function hostIdFor(string $tenantId, string $hostname): ?int
    {
        $row = $this->central->queryOne(
            'SELECT host_id FROM tenant_hosts WHERE tenant_id = :t AND hostname = :h',
            ['t' => $tenantId, 'h' => $hostname],
        );

        return $row === null ? null : (int) $row['host_id'];
    }

    private static function defaultPort(string $driver): int
    {
        return match ($driver) {
            'pgsql'  => 5432,
            'sqlsrv' => 1433,
            default  => 3306,
        };
    }
}
