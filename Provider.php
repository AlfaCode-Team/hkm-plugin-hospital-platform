<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Contracts\ModuleContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Cli\CliPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\HttpPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Worker\WorkerPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HashingPort;
use Plugins\HospitalPlatform\API\Contracts\HospitalDirectoryContract;
use Plugins\HospitalPlatform\API\Contracts\HospitalProvisioningContract;
use Plugins\HospitalPlatform\API\Contracts\HospitalSchemaContract;
use Plugins\HospitalPlatform\API\Contracts\PlatformAuthContract;
use Plugins\HospitalPlatform\Application\Services\HospitalDirectory;
use Plugins\HospitalPlatform\Application\Services\HospitalProvisioning;
use Plugins\HospitalPlatform\Application\Services\HospitalSchemaService;
use Plugins\HospitalPlatform\Application\Services\PlatformAuth;
use Plugins\HospitalPlatform\Infrastructure\Persistence\HospitalRegistryRepository;
use Plugins\HospitalPlatform\Infrastructure\Persistence\PlatformSessionRepository;
use Plugins\HospitalPlatform\Infrastructure\Persistence\TenantSchemaRepository;
use Plugins\HospitalPlatform\Infrastructure\Provisioning\HospitalMigrator;
use Plugins\HospitalPlatform\Infrastructure\Provisioning\HospitalProvisioner;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;
use Plugins\Tenancy\API\Contracts\TenantHostServiceContract;

/**
 * The control plane of this cloud: hospitals, as tenants.
 *
 * Reads the Tenancy plugin's registry (`tenants`, `tenant_hosts`) and
 * provisions into it. Owns exactly one table of its own,
 * `platform_sessions` — the sign-ins on the control-plane host, kept separate
 * from the Auth plugin's `auth_sessions` because provisioning rights across
 * the whole fleet are not the same grant as one hospital's staff login.
 */
final class Provider implements ModuleContract
{
    public function solves(): string
    {
        return 'hospital.platform';
    }

    /**
     * Mirrors module.json. Ports are not listed — they resolve from the core.
     *
     * `audit.trail` is here because Tenancy's `TenantHostService` depends on
     * `AuditServiceContract` while Tenancy's own manifest does not declare
     * `audit.trail` — its CLI commands get away with it by registering the
     * Audit provider into a scoped container by hand. On an HTTP request there
     * is no such hand, so resolving the host service without this line fails
     * with "No binding found for AuditServiceContract in scope [kernel]".
     */
    public function requires(): array
    {
        return ['database.management', 'tenancy.routing', 'audit.trail'];
    }

    public function exposes(): array
    {
        return [
            HospitalDirectoryContract::class,
            // Narrow on purpose, and separate from the read-only directory:
            // see HospitalProvisioningContract for why provisioning is not a
            // method on the listing contract.
            HospitalProvisioningContract::class,
            PlatformAuthContract::class,
            // Separate from the directory on purpose — see the contract's docblock:
            // every method on it opens every hospital's own database.
            HospitalSchemaContract::class,
        ];
    }

    public function register(ModuleContainer $container): void
    {
        $container->bindInternal(
            HospitalRegistryRepository::class,
            static fn($c): HospitalRegistryRepository => new HospitalRegistryRepository(
                $c->make(DatabasePort::class),
            ),
        );

        $container->bind(
            HospitalDirectoryContract::class,
            static fn($c): HospitalDirectory => new HospitalDirectory(
                $c->make(HospitalRegistryRepository::class),
            ),
        );

        $container->bindInternal(
            PlatformSessionRepository::class,
            static fn($c): PlatformSessionRepository => new PlatformSessionRepository(
                $c->make(DatabasePort::class),
            ),
        );

        $container->bind(
            PlatformAuthContract::class,
            static fn($c): PlatformAuth => new PlatformAuth(
                $c->make(PlatformSessionRepository::class),
                $c->make(HashingPort::class),
                $c->make(ClockPort::class),
            ),
        );

        $container->bindInternal(
            HospitalProvisioner::class,
            static fn($c): HospitalProvisioner => new HospitalProvisioner(
                $c->make(DatabasePort::class),
                $c->make(EncryptionPort::class),
            ),
        );

        $container->bind(
            HospitalProvisioningContract::class,
            static fn($c): HospitalProvisioning => new HospitalProvisioning(
                $c->make(DatabasePort::class),
                $c->make(HospitalProvisioner::class),
                $c->make(TenantHostServiceContract::class),
            ),
        );

        // No constructor dependencies: this repository is handed the hospital's
        // DatabasePort per call, because it is asked about a different database
        // every time. See its docblock.
        $container->bindInternal(
            TenantSchemaRepository::class,
            static fn(): TenantSchemaRepository => new TenantSchemaRepository(),
        );

        $container->bindInternal(
            HospitalMigrator::class,
            static fn($c): HospitalMigrator => new HospitalMigrator(
                $c->make(DatabasePort::class),
                $c->make(EncryptionPort::class),
            ),
        );

        // TenantConnectionResolverContract resolves because `tenancy.routing` is
        // in requires[] — the same route this module's own host service takes.
        $container->bind(
            HospitalSchemaContract::class,
            static fn($c): HospitalSchemaService => new HospitalSchemaService(
                $c->make(HospitalRegistryRepository::class),
                $c->make(TenantConnectionResolverContract::class),
                $c->make(TenantSchemaRepository::class),
                $c->make(HospitalMigrator::class),
            ),
        );
    }

    public function boot(HttpPipeline $http, CliPipeline $cli, WorkerPipeline $worker, EventBus $events): void
    {
        // Both commands are ALSO declared in module.json, but that list alone
        // would not register them: DeclaredCommands skips any entry whose
        // constructor takes a parameter — optional ones included — so a command
        // with dependencies stays boot()'s job. Declaring them in both places
        // is not redundant; the manifest is what `hkm plugins` and the command
        // inventory read, and this is what makes them runnable.
        //
        // The class-string form resolves them through the CoreContainer, which
        // is exactly right here: its DatabasePort is the CENTRAL connection,
        // and the central registry is the only thing these two touch. Nothing
        // is constructed until a CLI process materialises, so an HTTP request
        // pays nothing for this.
        $cli->command(Infrastructure\Cli\AddHospitalCommand::class);
        $cli->command(Infrastructure\Cli\ListHospitalsCommand::class);
        $cli->command(Infrastructure\Cli\AddPlatformAdminCommand::class);

        // The two that reach INTO a hospital are the exception: they need
        // Tenancy's connection RESOLVER, which is a module-scoped binding the
        // CoreContainer cannot autowire. So they are built from a scoped
        // container, and deferred — the callback runs only when a CLI process
        // materialises, so an HTTP request never constructs a resolver it will
        // not use.
        $cli->defer(static function (CliPipeline $cli): void {
            $core      = $cli->container();
            $container = new ModuleContainer($core);

            $container->setScope('database.management');
            (new \Plugins\Database\Provider())->register($container);
            $container->setScope('tenancy.routing');
            (new \Plugins\Tenancy\Provider())->register($container);

            $central     = $core->make(DatabasePort::class);
            $connections = $container->make(TenantConnectionResolverContract::class);

            $cli->command(new Infrastructure\Cli\OpenHospitalCommand($central, $connections, $core));
            $cli->command(new Infrastructure\Cli\AddStaffCommand($central, $connections, $core));
        });
    }
}
