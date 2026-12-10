<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;
use Plugins\HospitalPlatform\Infrastructure\Provisioning\HospitalProvisioner;

/**
 * hospital:add — bring one hospital onto this cloud.
 *
 *   hospital:add --name="Red Sea Specialized Medical Service" --slug=redsea
 *
 * Creates the hospital's own database (SQLite) or connects to one already
 * created (every other driver), applies the clinical schema, and registers it
 * so Tenancy can route to it.
 *
 * It does NOT register a hostname. That step belongs to Tenancy's
 * `tenant:host:add`, which owns the DNS-ownership challenge and writes the
 * audit line — reimplementing it here would be a second, quieter way to make a
 * hostname trusted. The command prints the exact line to run next.
 */
final class AddHospitalCommand extends AbstractCommand
{
    public function __construct(
        private readonly DatabasePort $central,
        private readonly EncryptionPort $crypto,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'hospital:add';
        $this->description = 'Provision a hospital as an isolated tenant (database + clinical schema)';

        $this->addOption('name', '', 'Display name, e.g. "Red Sea Specialized Medical Service"', acceptsValue: true);
        $this->addOption('slug', '', 'DNS/database-safe id, ^[a-z0-9-]+$', acceptsValue: true);
        $this->addOption('driver', '', 'sqlite|mysql|pgsql|sqlsrv (default: DB_DRIVER)', acceptsValue: true);
        $this->addOption('db-name', '', 'Existing database name — required unless --driver=sqlite', acceptsValue: true);
        $this->addOption('db-user', '', 'Database user', acceptsValue: true, default: '');
        $this->addOption('db-password', '', 'Database password (stored encrypted)', acceptsValue: true, default: '');
        $this->addOption('db-host', '', 'Database host', acceptsValue: true, default: '127.0.0.1');
        $this->addOption('db-port', '', 'Database port', acceptsValue: true, default: '');
        $this->addOption('host', '', 'Hostname this hospital will answer on — printed in the next step', acceptsValue: true, default: '');
    }

    protected function handle(): int
    {
        $name   = trim((string) $this->option('name', ''));
        $slug   = strtolower(trim((string) $this->option('slug', '')));
        $driver = strtolower(trim((string) $this->option('driver', ''))) ?: strtolower((string) (env('DB_DRIVER') ?: 'sqlite'));

        if ($name === '' || $slug === '') {
            $this->error('Required: --name "<display name>" --slug <id>');

            return self::FAILURE;
        }

        if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
            $this->error("Invalid --slug [{$slug}] — lower-case letters, digits and hyphens only.");

            return self::FAILURE;
        }

        $driver = match ($driver) {
            'sqlite', 'sqlite3'               => 'sqlite',
            'mysql', 'mariadb'                => 'mysql',
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'sqlsrv', 'mssql', 'sqlserver'    => 'sqlsrv',
            default                           => '',
        };

        if ($driver === '') {
            $this->error('Unsupported --driver — use sqlite, mysql, pgsql or sqlsrv.');

            return self::FAILURE;
        }

        $template = base_path('database/tenant-template');

        if (!is_dir($template)) {
            $this->error("No tenant template at [{$template}] — enable the Hospital plugin first.");

            return self::FAILURE;
        }

        $provisioner = new HospitalProvisioner($this->central, $this->crypto);

        if ($provisioner->slugTaken($slug)) {
            $this->error("A hospital with slug [{$slug}] is already registered.");

            return self::FAILURE;
        }

        $connection = $this->connectionFor($driver, $slug);

        if ($connection === null) {
            return self::FAILURE;
        }

        if ($driver === 'sqlite' && is_file($connection['database'])) {
            $this->error(
                "A database file already exists at [{$connection['database']}] but no hospital is "
                . 'registered against it. It holds somebody\'s records — move it aside deliberately, '
                . 'or pick another --slug.',
            );

            return self::FAILURE;
        }

        $this->section('Provision hospital');
        $this->info("  name     {$name}");
        $this->info("  slug     {$slug}");
        $this->info("  driver   {$driver}");
        $this->info("  database {$connection['database']}");
        $this->newLine();

        try {
            $result = $provisioner->provision($name, $slug, $connection, $template);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            if ($driver !== 'sqlite') {
                $this->newLine();
                $this->alertInfo('If the database does not exist yet', $this->ddlHint($driver, $connection));
            }

            return self::FAILURE;
        }

        $this->success(
            "Hospital [{$slug}] registered as tenant [{$result['tenantId']}] — "
            . "{$result['applied']} migration(s) applied.",
        );

        $host = strtolower(trim((string) $this->option('host', ''))) ?: "{$slug}.hms.local";

        $this->newLine();
        $this->alertWarning('Not reachable yet — one step remains', [
            'Strict tenant routing answers an unregistered host with 404, so until a',
            'VERIFIED host points at this hospital, nothing can reach it:',
            '',
            "  hkm cli tenant:host:add --tenant={$result['tenantId']} \\",
            "      --host={$host} --verified --primary",
        ]);

        return self::SUCCESS;
    }

    /**
     * @return array{driver: string, database: string, host: string, port: int, username: string, password: string}|null
     */
    private function connectionFor(string $driver, string $slug): ?array
    {
        if ($driver === 'sqlite') {
            $provisioner = new HospitalProvisioner($this->central, $this->crypto);

            return [
                'driver'   => 'sqlite',
                'database' => $provisioner->sqlitePathFor($slug),
                'host'     => '',
                'port'     => 0,
                'username' => '',
                'password' => '',
            ];
        }

        $dbName = trim((string) $this->option('db-name', ''));
        $dbUser = trim((string) $this->option('db-user', ''));

        if ($dbName === '' || $dbUser === '') {
            $this->error("--driver={$driver} needs an existing database: pass --db-name and --db-user.");

            return null;
        }

        $port = (int) ($this->option('db-port', '') ?: match ($driver) {
            'pgsql'  => 5432,
            'sqlsrv' => 1433,
            default  => 3306,
        });

        return [
            'driver'   => $driver,
            'database' => $dbName,
            'host'     => (string) $this->option('db-host', '127.0.0.1'),
            'port'     => $port,
            'username' => $dbUser,
            'password' => (string) $this->option('db-password', ''),
        ];
    }

    /**
     * The SQL an administrator runs, printed rather than executed.
     *
     * This process holds one hospital's credentials, not a server's. Running
     * CREATE DATABASE from here would mean it held credentials that could drop
     * one — for every request, on every deployment, for the sake of a step
     * taken once.
     *
     * @param  array{driver: string, database: string, host: string, port: int, username: string, password: string} $connection
     * @return list<string>
     */
    private function ddlHint(string $driver, array $connection): array
    {
        $db   = $connection['database'];
        $user = $connection['username'];

        return match ($driver) {
            'pgsql' => [
                "CREATE DATABASE {$db};",
                "CREATE USER {$user} WITH PASSWORD '<password>';",
                "GRANT ALL PRIVILEGES ON DATABASE {$db} TO {$user};",
            ],
            'sqlsrv' => [
                "CREATE DATABASE [{$db}];",
                "CREATE LOGIN [{$user}] WITH PASSWORD = '<password>';",
                "USE [{$db}]; CREATE USER [{$user}] FOR LOGIN [{$user}];",
                "ALTER ROLE db_owner ADD MEMBER [{$user}];",
            ],
            default => [
                "CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;",
                "CREATE USER '{$user}'@'%' IDENTIFIED BY '<password>';",
                "GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$user}'@'%';",
                'FLUSH PRIVILEGES;',
            ],
        };
    }
}
