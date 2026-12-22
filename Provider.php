<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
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
use Plugins\HospitalPlatform\API\Contracts\HospitalBranchesContract;
use Plugins\HospitalPlatform\API\Contracts\HospitalDirectoryContract;
use Plugins\HospitalPlatform\API\Contracts\HospitalOpeningContract;
use Plugins\HospitalPlatform\API\Contracts\HospitalProvisioningContract;
use Plugins\HospitalPlatform\API\Contracts\HospitalSchemaContract;
use Plugins\HospitalPlatform\API\Contracts\PlatformAuthContract;
use Plugins\HospitalPlatform\Application\Services\HospitalBranches;
use Plugins\HospitalPlatform\Application\Services\HospitalDirectory;
use Plugins\HospitalPlatform\Application\Services\HospitalOpening;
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
            // The step AFTER provisioning: a database with 33 empty tables
            // cannot be signed in to, and this is what gives it its first
            // branch and its owner. Separate from provisioning because the
            // two fail independently and only one of them mints a credential.
            HospitalOpeningContract::class,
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

        // CoreContainer, not the request container: HospitalOpening builds a
        // ModuleContainer of its own per hospital, on that hospital's
        // connection, and needs the app-lifetime parent to build it from.
        $container->bind(
            HospitalOpeningContract::class,
            static fn($c): HospitalOpening => new HospitalOpening(
                $c->make(DatabasePort::class),
                $c->make(TenantConnectionResolverContract::class),
                $c->make(CoreContainer::class),
            ),
        );

        // CoreContainer for the same reason HospitalOpening takes one: it builds
        // a ModuleContainer per hospital on that hospital's connection, and an
        // autowired empty container would fail later and further away.
        $container->bind(
            HospitalBranchesContract::class,
            static fn($c): HospitalBranches => new HospitalBranches(
                $c->make(TenantConnectionResolverContract::class),
                $c->make(CoreContainer::class),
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
        // ── THE CORE CONTAINER, BOUND UNDER ITS OWN NAME ────────────────────
        //
        // HospitalOpening builds a ModuleContainer per hospital, on that
        // hospital's connection, and needs the app-lifetime parent to build it
        // from. Nothing in the kernel binds CoreContainer::class, and that
        // omission is not inert: bind-it AUTOWIRES it instead, handing out a
        // brand-new EMPTY container that resolves none of the ports. The
        // failure then surfaces far from here, as a missing DatabasePort deep
        // inside a provider's register().
        //
        // boot() is the one place with both the real core and permission to
        // write to it — Kernel::materialize() wires every module here and
        // freezes the container on the next line, so this is legal now and
        // would throw a LogicException a moment later.
        $core = $cli->container();

        if (!$core->has(CoreContainer::class)) {
            $core->instance(CoreContainer::class, $core);
        }

        // EVERY command in this plugin is ALSO declared in module.json —
        // these three and the four deferred ones below — but that list alone
        // registers NONE of them: DeclaredCommands skips any entry whose
        // constructor takes a parameter, optional ones included, and all seven
        // take dependencies. So registration is always boot()'s job here, and
        // `commands[]` is pure inventory: it is what `hkm plugins` and the
        // compiled command manifest read, and leaving a command out of it hides
        // the command from both while this call still makes it runnable.
        //
        // Which is why a command is declared there even when it is built in the
        // deferred callback below. Needing a module-scoped dependency explains
        // where a command is CONSTRUCTED; it never explains leaving it out of
        // the manifest.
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

            // `hospital:open` no longer builds a hospital scope itself — that
            // moved to HospitalOpening, so the console and the terminal mint an
            // owner through one piece of code rather than two.
            $cli->command(new Infrastructure\Cli\OpenHospitalCommand(
                new Application\Services\HospitalOpening($central, $connections, $core),
            ));
            $cli->command(new Infrastructure\Cli\AddStaffCommand($central, $connections, $core));

            // The shift sweep. Same reason it is constructed here rather than
            // above: it opens a HOSPITAL's database, so it needs the Tenancy
            // resolver the CoreContainer cannot autowire. It is in `commands[]`
            // like the rest. Cron runs it; see the class.
            $cli->command(new Infrastructure\Cli\CloseShiftsCommand($central, $connections, $core));

            // The lab-field sweep, constructed here for the same reason: it
            // reads a HOSPITAL's catalogue. Unlike the shift sweep it is not
            // for cron — it reports by default and repairs only with
            // --restore, because it rewrites clinical configuration after a
            // fault. See the class.
            $cli->command(new Infrastructure\Cli\LabFieldsCommand($central, $connections, $core));

            // `hospital:schema` is constructed HERE and not above with the
            // three class-string commands: it reads and migrates a hospital's
            // own database, so it needs the same Tenancy resolver those two do,
            // and the CoreContainer cannot autowire a module-scoped binding.
            // It is in `commands[]` as well, and that matters more for this one
            // than for any other: five migration docblocks under the project's
            // tenant template tell an operator to run `hospital:schema --apply`,
            // so it has to be findable in the inventory they are reading from.
            $registry = new Infrastructure\Persistence\HospitalRegistryRepository($central);

            $cli->command(new Infrastructure\Cli\SchemaCommand(
                new Application\Services\HospitalSchemaService(
                    $registry,
                    $connections,
                    new Infrastructure\Persistence\TenantSchemaRepository(),
                    new Infrastructure\Provisioning\HospitalMigrator(
                        $central,
                        $core->make(EncryptionPort::class),
                    ),
                ),
                new Application\Services\HospitalDirectory($registry),
            ));
        });
    }
}
