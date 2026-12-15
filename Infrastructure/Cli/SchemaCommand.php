<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use Plugins\HospitalPlatform\API\Contracts\HospitalSchemaContract;
use Plugins\HospitalPlatform\Application\Services\HospitalDirectory;

/**
 * hospital:schema — what each hospital is MISSING, and optionally apply it.
 *
 * ── WHY THIS EXISTS ───────────────────────────────────────────────────────
 * `HospitalSchemaService` could already measure and migrate a hospital, and
 * NOTHING CALLED EITHER. The service was bound in `Provider::register()` and
 * reachable from no command and no route, so the only moment a hospital's
 * schema was ever applied was `hospital:add` — at provisioning, once.
 *
 * The consequence was not theoretical. Seven clinical departments shipped with
 * their tables in the tenant template, and on this cloud's own demo hospital
 * every one of their endpoints answered 500: `GET /coding/icd10`,
 * `/imaging/modalities`, `/maternity/pregnancies`, `/theatre/theatres`,
 * `/blood/donors`, `/momo/collections`. Reads and writes alike, for every role
 * the matrix allows, because the tables were not there. The permission checks
 * passed and the query failed, so the console showed a department that existed
 * and could not be used — on a database that had been provisioned before those
 * departments were written.
 *
 * Read-only by default: it PRINTS what is pending and changes nothing. `--apply`
 * is the write, and it is per hospital unless `--all` is given, because
 * migrating every hospital on a cloud is not something to do by forgetting an
 * argument.
 */
final class SchemaCommand extends AbstractCommand
{
    public function __construct(
        private readonly HospitalSchemaContract $schema,
        private readonly HospitalDirectory $directory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'hospital:schema';
        $this->description = 'Show (and with --apply, run) the tenant migrations a hospital has not applied';

        // Declared, or the parser rejects them as unknown — setting `$this->name`
        // is not enough, and an undeclared flag is refused before `handle()`.
        $this->addOption('hospital', '', 'Slug of one hospital, e.g. --hospital=demo', acceptsValue: true, default: '');
        $this->addOption('apply', '', 'Actually run what is pending (default: report only)');
        $this->addOption('all', '', 'Apply to EVERY hospital on this cloud');
    }

    protected function handle(): int
    {
        // `hasOption()` and not `option() !== null`: a bare `--apply` with no
        // value lands as a truthy flag, and `option()` would return that flag's
        // value rather than tell you it was present.
        $all   = $this->hasOption('all');
        $apply = $this->hasOption('apply') || $all;
        $only  = trim((string) $this->option('hospital', ''));

        if ($apply && !$all && $only === '') {
            $this->error('Name the hospital: --hospital=<slug> --apply, or --all to do every one.');

            return self::FAILURE;
        }

        $bySlug = [];

        foreach ($this->directory->all() as $hospital) {
            $bySlug[$hospital->tenantId] = $hospital->slug;
        }

        $this->section($apply ? 'Applying the clinical schema' : 'Clinical schema per hospital');

        $rows    = [];
        $stalled = 0;

        foreach ($this->schema->states() as $tenantId => $state) {
            $slug = $bySlug[$tenantId] ?? $tenantId;

            if ($only !== '' && $slug !== $only) {
                continue;
            }

            if (!$state->reachable) {
                $rows[] = [$slug, '—', '—', $state->problem];
                $stalled++;

                continue;
            }

            $pending = \count($state->pending);

            if ($apply && $pending > 0) {
                // One hospital's failure must not stop the rest: a cloud with
                // eight hospitals and one bad credential should still migrate
                // the seven, and say which one it could not.
                try {
                    $ran     = $this->schema->migrate($tenantId);
                    $rows[]  = [$slug, (string) $state->applied, '+' . $ran, 'applied'];

                    continue;
                } catch (\Throwable $e) {
                    $rows[] = [$slug, (string) $state->applied, (string) $pending, 'FAILED: ' . $e->getMessage()];
                    $stalled++;

                    continue;
                }
            }

            $rows[] = [
                $slug,
                (string) $state->applied,
                (string) $pending,
                $pending === 0 ? 'up to date' : implode(', ', array_slice($state->pending, 0, 3))
                    . ($pending > 3 ? ' …' : ''),
            ];
        }

        $this->table()
            ->headers(['hospital', 'applied', 'pending', $apply ? 'result' : 'what is missing'])
            ->rows($rows)
            ->render();

        $this->newLine();

        if ($stalled > 0) {
            $this->error("{$stalled} hospital(s) could not be read or migrated.");

            return self::FAILURE;
        }

        if (!$apply) {
            $this->info('Nothing was changed. Add --hospital=<slug> --apply to run what is pending.');
        }

        return self::SUCCESS;
    }
}
