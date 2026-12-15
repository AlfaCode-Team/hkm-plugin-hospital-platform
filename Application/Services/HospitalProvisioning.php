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

        $driver = self::normalizeDriver($connection['driver'] ?? '')
            ?? throw new \DomainException(
                'Unsupported database driver — choose sqlite, mysql, pgsql or sqlsrv.',
            );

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

            // A BLANK CREDENTIAL INHERITS THE CENTRAL ONE FROM .env.
            //
            // Neither the console nor the CLI creates a database: the operator
            // creates it on the same server the central registry already lives
            // on, then names it here. Asking them to re-type the login for that
            // server is asking for the one thing they have no new value for —
            // and an empty box used to reach PDO verbatim, so the schema step
            // failed with "Access denied for user ''@'localhost' (using
            // password: NO)" and the whole provision rolled back.
            //
            // Only when the chosen driver IS the central driver, because the
            // central login means nothing on a different engine. A DIFFERENT
            // host on the same engine still inherits: one MariaDB account is
            // routinely granted on several hosts, and the operator who meant
            // otherwise is the one who typed a username.
            //
            // The password follows the USERNAME, never independently. Typing a
            // username and leaving the password blank is a real combination —
            // a passwordless grant — and must not silently acquire the central
            // password, which would then be stored, encrypted, against a login
            // it does not belong to.
            $central = self::normalizeDriver(env('DB_DRIVER') ?? '') === $driver
                ? [
                    'host'     => trim((string) (env('DB_HOST') ?? '')),
                    'port'     => (int) (env('DB_PORT') ?? 0),
                    'username' => trim((string) (env('DB_USERNAME') ?? '')),
                    'password' => (string) (env('DB_PASSWORD') ?? ''),
                ]
                : ['host' => '', 'port' => 0, 'username' => '', 'password' => ''];

            $username = trim($connection['username'] ?? '');

            $resolved = [
                'driver'   => $driver,
                'database' => $database,
                'host'     => trim($connection['host'] ?? '') ?: ($central['host'] ?: '127.0.0.1'),
                'port'     => (int) ($connection['port'] ?? 0)
                    ?: ($central['port'] ?: self::defaultPort($driver)),
                'username' => $username ?: $central['username'],
                'password' => $username === ''
                    ? $central['password']
                    : (string) ($connection['password'] ?? ''),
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

    /**
     * Fold a driver spelling onto the four this plugin provisions.
     *
     * Shared by the operator's choice and by DB_DRIVER so the two are compared
     * on the same footing: .env says `mysql` where a form may say `mariadb`,
     * and a string comparison of the raw values would decide they are different
     * engines and withhold the central credentials for no reason.
     *
     * Returns null rather than throwing — the caller decides whether an
     * unknown value is a refusal (the operator's) or simply not a match
     * (.env's, which may legitimately be sqlite or absent).
     */
    private static function normalizeDriver(mixed $driver): ?string
    {
        return match (strtolower(trim((string) $driver))) {
            'sqlite', 'sqlite3'               => 'sqlite',
            'mysql', 'mariadb'                => 'mysql',
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'sqlsrv', 'mssql', 'sqlserver'    => 'sqlsrv',
            default                           => null,
        };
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
