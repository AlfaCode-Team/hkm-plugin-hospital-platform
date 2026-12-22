<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\API\Contracts\CatalogServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\HospitalPlatform\Application\Services\HospitalDirectory;
use Plugins\HospitalPlatform\Application\Support\HospitalScope;
use Plugins\HospitalPlatform\Infrastructure\Persistence\HospitalRegistryRepository;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * hospital:lab:fields — lab tests that cannot report a result, and the repair.
 *
 * ── WHAT WENT WRONG, AND WHY A COMMAND EXISTS FOR IT ──────────────────────
 * `CatalogService::update()` replaces a lab test's result fields wholesale: it
 * voids every existing definition and inserts the replacements. Given an EMPTY
 * set it did the first half and not the second, leaving a test that is still
 * orderable and can never be reported on — `enterResults()` refuses it and the
 * result-field picker offers nothing.
 *
 * It was reachable by accident, which is what made it serious. The console
 * drops a row nobody typed into, so opening "Set result fields" and pressing
 * Save sent an empty set, and a test that had reported correctly for months
 * was silently unreportable with "Lab test updated." on the screen. `update()`
 * now refuses an empty set, so no new damage can be done; this finds and fixes
 * what was already done.
 *
 * ── NOTHING WAS ACTUALLY LOST ─────────────────────────────────────────────
 * Voiding writes `is_voided`, the void columns and the sync tail, and touches
 * no part of the definition: every name, unit, range and type is still on disk
 * ({@see \Plugins\Hospital\Infrastructure\Persistence\HospitalRepository::voidWhere()}).
 * So the repair is exact rather than a reconstruction.
 *
 * ── REPORT BY DEFAULT, REPAIR ONLY WHEN ASKED ─────────────────────────────
 * The opposite default to {@see CloseShiftsCommand}, which writes unless told
 * `--dry-run`. That command does a routine thing on a schedule; this one
 * rewrites clinical configuration after a fault, and an operator should read
 * what it found before any of it is put back. So the bare command writes
 * nothing and `--restore` is deliberate.
 *
 *      hkm cli hospital:lab:fields --all
 *      hkm cli hospital:lab:fields --hospital=demo --restore
 *
 * ── WHY IT LIVES IN THE PLATFORM PLUGIN ───────────────────────────────────
 * {@see CloseShiftsCommand}'s reason exactly: it needs the LIST of hospitals,
 * which is this plugin's registry, and a hospital-scoped service, which is the
 * Hospital module's. A command inside the hospital plugin could only ever
 * examine the one tenant a request had already resolved — and the first
 * question after a fault like this is "how many hospitals is this true of".
 *
 * ── IT RUNS AS THE MACHINE ────────────────────────────────────────────────
 * `HospitalContext::machine(null, '')` — owner role, no branch, because the
 * catalogue belongs to the hospital rather than to a branch and there is no
 * signed-in person to attribute an automated repair to.
 */
final class LabFieldsCommand extends AbstractCommand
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
        $this->name        = 'hospital:lab:fields';
        $this->description = 'Find lab tests that cannot report a result, and restore their fields';

        // Declared, or the parser refuses them as unknown before `handle()`
        // ever runs — see SchemaCommand.
        $this->addOption('hospital', '', 'Slug of one hospital, e.g. --hospital=demo', acceptsValue: true, default: '');
        $this->addOption('all', '', 'Examine EVERY hospital on this cloud');
        $this->addOption('restore', '', 'Put the voided result fields back (writes)');
    }

    protected function handle(): int
    {
        $slug = trim((string) $this->option('hospital', ''));
        $all  = (bool) $this->option('all');

        if ($slug === '' && !$all) {
            $this->error('Name a hospital with --hospital=slug, or examine them all with --all.');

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

        $restore = (bool) $this->option('restore');
        $context = HospitalContext::machine(null, '');

        $rows       = [];
        $affected   = 0;
        $repaired   = 0;
        $unfixable  = 0;
        $waiting    = 0;
        $broken     = 0;

        $this->section($restore ? 'Restoring lost result fields' : 'Lab tests that cannot report a result');

        foreach ($hospitals as $hospital) {
            // A registered but unreachable hospital is SKIPPED and reported,
            // not failed: `hospital:list` is the command that exists to fail on
            // that, and this one should still report every hospital it CAN read.
            if (!$hospital->isServing()) {
                $rows[] = [$hospital->slug, '—', '—', '—', $hospital->stalledBecause()];

                continue;
            }

            try {
                $catalog = $this->catalogOf($hospital->tenantId);

                foreach ($catalog->fieldLoss($context) as $test) {
                    ++$affected;
                    $waiting += $test['waiting'];

                    if (!$test['recoverable']) {
                        ++$unfixable;
                        $rows[] = [
                            $hospital->slug,
                            $test['name'],
                            '0',
                            (string) $test['waiting'],
                            'never had any — add them by hand',
                        ];

                        continue;
                    }

                    $names = implode(', ', array_map(
                        static fn (array $f): string => (string) $f['field_name'],
                        $test['fields'],
                    ));

                    if (!$restore) {
                        $rows[] = [
                            $hospital->slug,
                            $test['name'],
                            (string) \count($test['fields']),
                            (string) $test['waiting'],
                            'recoverable: ' . $names,
                        ];

                        continue;
                    }

                    $catalog->restoreFields($context, $test['id']);
                    ++$repaired;

                    $rows[] = [
                        $hospital->slug,
                        $test['name'],
                        (string) \count($test['fields']),
                        (string) $test['waiting'],
                        'restored: ' . $names,
                    ];
                }
            } catch (\Throwable $e) {
                ++$broken;
                $rows[] = [$hospital->slug, '—', '—', '—', $e->getMessage()];
            }
        }

        if ($rows === []) {
            $this->success('Every lab test on every hospital examined can report a result.');

            return self::SUCCESS;
        }

        $this->table()
            ->headers(['hospital', 'lab test', $restore ? 'restored' : 'recoverable', 'waiting', 'state'])
            ->rows($rows)
            ->render();

        if ($affected === 0) {
            $this->success('No lab test is missing its result fields.');

            return $broken > 0 ? self::FAILURE : self::SUCCESS;
        }

        if ($waiting > 0) {
            // Said separately and first: this is the part with a patient behind
            // it. A sample has been taken that nobody can report on.
            $this->warning(sprintf(
                '%d order%s already waiting on a test that cannot be reported.',
                $waiting,
                $waiting === 1 ? ' is' : 's are',
            ));
        }

        if (!$restore) {
            $this->warning(sprintf(
                '%d test%s affected. Nothing was written — re-run with --restore to put the fields back.',
                $affected,
                $affected === 1 ? ' is' : 's are',
            ));
        } elseif ($repaired > 0) {
            $this->success(sprintf(
                '%d test%s restored. Each branch node picks the fields up on its next sync.',
                $repaired,
                $repaired === 1 ? ' was' : 's were',
            ));
        }

        if ($unfixable > 0) {
            $this->warning(sprintf(
                '%d test%s no voided fields to restore and must be configured by hand.',
                $unfixable,
                $unfixable === 1 ? ' has' : 's have',
            ));
        }

        // Non-zero when a hospital could not be read, or when damage is still
        // present. A report that found damage has NOT fixed it, and a cron that
        // treated that as success would hide it.
        return ($broken > 0 || (!$restore && $affected > 0) || $unfixable > 0)
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * A `CatalogServiceContract` bound to ONE hospital's database.
     *
     * {@see HospitalScope} carries the reason `DatabasePort` is bound as an
     * INSTANCE rather than resolved: the resolver would hand back the CENTRAL
     * connection, and this would then read the registry database, which has no
     * lab tests at all.
     */
    private function catalogOf(string $tenantId): CatalogServiceContract
    {
        $db = $this->connections->for($tenantId);

        /** @var CatalogServiceContract */
        return HospitalScope::build($this->core, $db, new TransactionManager($db), self::class)
            ->make(CatalogServiceContract::class);
    }
}
