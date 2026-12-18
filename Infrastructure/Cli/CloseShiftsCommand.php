<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\API\Contracts\ShiftServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Provider as HospitalProvider;
use Plugins\HospitalPlatform\Application\Services\HospitalDirectory;
use Plugins\HospitalPlatform\Infrastructure\Persistence\HospitalRegistryRepository;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * hospital:shifts:close — close every till that is past the end of its shift.
 *
 * ── WHY A COMMAND AND NOT A TIMER ─────────────────────────────────────────
 * "Automatically close the day shift at 6:00 PM." Nothing in this cloud runs
 * at six o'clock: the hospital module declares no `servers[]` and no `jobs[]`,
 * and under PHP-FPM there is no process between requests. A lazy check on the
 * next request would also miss the one case that matters most — everybody went
 * home without counting the drawer, so no request arrives at all.
 *
 * So it is cron's job, and this is what cron runs:
 *
 *      *\/15 * * * *  cd /path/to/project && hkm cli hospital:shifts:close --all
 *
 * Every fifteen minutes is enough. The deadline is recorded against the shift,
 * not against the moment the sweep ran ({@see ShiftService::closeUncounted()}),
 * so a till that should have closed at 18:00 and is swept at 18:12 is still
 * closed AT 18:00 and lands in the right day's reconciliation. The interval
 * therefore changes how soon an administrator is told, and nothing else.
 *
 * ── IDEMPOTENT, SO A DOUBLED CRON IS HARMLESS ─────────────────────────────
 * A closed shift is not in `ShiftRepository::stillOpen()`, and one that is open
 * but inside its window is skipped. Two overlapping runs do the same nothing.
 *
 * ── WHY IT LIVES IN THE PLATFORM PLUGIN ───────────────────────────────────
 * It needs two things that are in different modules: the LIST of hospitals,
 * which is this plugin's registry, and a hospital-scoped `ShiftServiceContract`,
 * which is the Hospital module's. Reaching into a hospital from here is the
 * established pattern — see {@see AddStaffCommand::hospitalScope()} and
 * {@see SchemaCommand} — and the alternative, a command inside the hospital
 * plugin, could only ever sweep the one tenant a request already resolved.
 *
 * ── IT RUNS AS THE MACHINE ────────────────────────────────────────────────
 * `HospitalContext::machine(null, '')` — owner role, no branch, so the sweep
 * sees every till in the hospital rather than one branch's. There is no signed
 * -in user to attribute an automatic close to, and inventing one would put a
 * real person's name on a drawer they never counted.
 */
final class CloseShiftsCommand extends AbstractCommand
{
    public function __construct(
        private readonly DatabasePort $central,
        private readonly TenantConnectionResolverContract $connections,
        private readonly CoreContainer $core,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'hospital:shifts:close';
        $this->description = 'Close tills left open past the end of their shift';

        // Declared, or the parser refuses them as unknown before `handle()` —
        // see SchemaCommand.
        $this->addOption('hospital', '', 'Slug of one hospital, e.g. --hospital=demo', acceptsValue: true, default: '');
        $this->addOption('all', '', 'Sweep EVERY hospital on this cloud');
        $this->addOption('dry-run', '', 'Report what would close and change nothing');
    }

    protected function handle(): int
    {
        $slug = trim((string) $this->option('hospital', ''));
        $all  = (bool) $this->option('all');

        if ($slug === '' && !$all) {
            $this->error('Name a hospital with --hospital=slug, or sweep them all with --all.');

            return self::FAILURE;
        }

        $directory = new HospitalDirectory(new HospitalRegistryRepository($this->central));
        $hospitals = $all
            ? $directory->all()
            : array_values(array_filter([$directory->bySlug($slug)]));

        if ($hospitals === []) {
            $this->error($all
                ? 'No hospitals are registered on this cloud.'
                : "No hospital registered with slug [{$slug}]. Run `hospital:list`.");

            return self::FAILURE;
        }

        $dryRun  = (bool) $this->option('dry-run');
        $rows    = [];
        $closed  = 0;
        $broken  = 0;

        $this->section($dryRun ? 'Tills that would be closed' : 'Closing overdue tills');

        foreach ($hospitals as $hospital) {
            // A hospital registered but not yet reachable is SKIPPED and
            // reported, not treated as a failure: `hospital:list` is the command
            // that exists to fail on that, and a sweep that exited non-zero for
            // it would page somebody every fifteen minutes about a known state.
            if (!$hospital->isServing()) {
                $rows[] = [$hospital->slug, '—', '—', $hospital->stalledBecause()];

                continue;
            }

            try {
                $shifts = $this->shiftsOf($hospital->tenantId);
                $result = $dryRun
                    ? $this->wouldClose($shifts)
                    : $shifts->closeOverdue(HospitalContext::machine(null, ''));

                $closed += $result['closed'];
                $rows[]  = [
                    $hospital->slug,
                    (string) $result['closed'],
                    (string) $result['skipped'],
                    $result['failed'] > 0 ? sprintf('%d failed', $result['failed']) : 'ok',
                ];

                if ($result['failed'] > 0) {
                    ++$broken;
                }
            } catch (\Throwable $e) {
                ++$broken;
                $rows[] = [$hospital->slug, '—', '—', $e->getMessage()];
            }
        }

        $this->table()
            ->headers(['hospital', $dryRun ? 'would close' : 'closed', 'still open', 'state'])
            ->rows($rows)
            ->render();

        if ($closed > 0) {
            // Two sentences, because a dry run that said "closed" would be
            // reporting a write it did not make — which is the one thing a
            // --dry-run must never do.
            $this->warning($dryRun
                ? sprintf(
                    '%d till%s past its deadline and WOULD be closed without a count. Nothing was written.',
                    $closed,
                    $closed === 1 ? ' is' : 's are',
                )
                : sprintf(
                    '%d till%s closed WITHOUT a count. The administrator has been notified for each.',
                    $closed,
                    $closed === 1 ? ' was' : 's were',
                ));
        }

        // Non-zero only when something actually went wrong. A quiet sweep that
        // closed nothing is the normal state at every hour but two, and a cron
        // entry that mailed on success would be silenced within a week.
        return $broken > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * What the sweep WOULD do, without writing.
     *
     * Deliberately asks the same service rather than re-deriving the deadline:
     * a dry run that computed "overdue" by its own rule would be a second
     * opinion, and the only thing worth knowing is what the real sweep will do.
     * `current()` is per user, so the count comes from the open tills and the
     * same `mustCloseBy` the service uses — via `closeOverdue` on a connection
     * nobody commits. There is no such connection here, so the honest answer is
     * the open-till count and a note that it is not a verdict.
     *
     * @return array{closed: int, skipped: int, failed: int, shifts: list<string>}
     */
    private function wouldClose(ShiftServiceContract $shifts): array
    {
        $open = $shifts->overdue(HospitalContext::machine(null, ''));

        return ['closed' => \count($open), 'skipped' => 0, 'failed' => 0, 'shifts' => $open];
    }

    /**
     * A `ShiftServiceContract` bound to ONE hospital's database.
     *
     * See {@see AddStaffCommand::hospitalScope()} for why `DatabasePort` is
     * bound as an INSTANCE rather than resolved: the resolver would hand back
     * the CENTRAL connection, and a sweep would then close tills in the
     * registry database, which has none.
     */
    private function shiftsOf(string $tenantId): ShiftServiceContract
    {
        $db        = $this->connections->for($tenantId);
        $container = new ModuleContainer($this->core);

        $container->setScope('hospital.operations');
        $container->instance(DatabasePort::class, $db);
        $container->instance(TransactionManager::class, new TransactionManager($db));

        (new HospitalProvider())->register($container);

        /** @var ShiftServiceContract */
        return $container->make(ShiftServiceContract::class);
    }
}
