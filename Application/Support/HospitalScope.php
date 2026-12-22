<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\Provider as HospitalProvider;

/**
 * A `hospital.operations` scope on ONE hospital's connection.
 *
 * ── THE CONTROL-PLANE PATTERN, IN ONE PLACE ─────────────────────────────────
 * This console writes to databases it does not own. Every such write goes the
 * same way: resolve the tenant's connection through Tenancy, stand up a module
 * container scoped to `hospital.operations` on it, register the HOSPITAL's own
 * provider into that container, and then use the hospital's repositories.
 *
 * The alternative — hand-rolled SQL from here — is a second definition of what
 * every hospital table looks like, and the first thing it gets wrong is the
 * sync tail (`rev`, `device_id`, `is_voided`) that every row in this product
 * carries.
 *
 * {@see \Plugins\HospitalPlatform\Application\Services\HospitalOpening} and
 * {@see \Plugins\HospitalPlatform\Application\Services\HospitalBranches} both
 * need it, and until this class existed each carried its own copy, identical
 * down to the wording and differing only in the class name in the error. A
 * third caller would have been a third copy.
 *
 * ── WHY IT IS STATIC ────────────────────────────────────────────────────────
 * It holds nothing. Injecting it would mean changing both services'
 * constructors and both `Provider::boot()` bindings to move four lines, and
 * every caller already holds the `CoreContainer` this needs.
 */
final class HospitalScope
{
    /** The scope name the hospital plugin's own bindings are registered under. */
    public const string NAME = 'hospital.operations';

    /**
     * @param TransactionManager $txn    the CALLER's own manager, never a second one
     *                                   built here: a caller that opens a transaction
     *                                   and the repositories resolved out of this
     *                                   container have to be counting one depth.
     * @param string             $caller the service asking, named in the assertion
     *                                   below so a failure says which one it was
     */
    public static function build(
        CoreContainer $core,
        DatabasePort $db,
        TransactionManager $txn,
        string $caller,
    ): ModuleContainer {
        // Nothing in the kernel binds CoreContainer::class, so a caller that
        // resolved one through plain autowiring holds a brand-new EMPTY
        // container rather than the application's. Everything below would then
        // appear to work and fail much later, inside a provider, on a missing
        // port. `Provider::boot()` binds the real one; this is the assertion
        // that says so out loud if it ever stops.
        if (!$core->has(DatabasePort::class)) {
            throw new \RuntimeException(
                $caller . ' was given a CoreContainer that resolves no DatabasePort, '
                . 'which means it is an autowired empty container and not the application\'s. '
                . 'See HospitalPlatform\Provider::boot().',
            );
        }

        $container = new ModuleContainer($core);
        $container->setScope(self::NAME);
        $container->instance(DatabasePort::class, $db);
        $container->instance(TransactionManager::class, $txn);

        (new HospitalProvider())->register($container);

        return $container;
    }
}
