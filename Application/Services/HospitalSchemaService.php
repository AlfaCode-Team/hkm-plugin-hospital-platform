<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use Plugins\HospitalPlatform\API\Contracts\HospitalSchemaContract;
use Plugins\HospitalPlatform\Domain\Hospital;
use Plugins\HospitalPlatform\Domain\SchemaState;
use Plugins\HospitalPlatform\Infrastructure\Persistence\HospitalRegistryRepository;
use Plugins\HospitalPlatform\Infrastructure\Persistence\TenantSchemaRepository;
use Plugins\HospitalPlatform\Infrastructure\Provisioning\HospitalMigrator;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * APPLICATION LAYER — which hospitals are running an out-of-date schema.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE FAILURE THIS EXISTS TO MAKE VISIBLE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * A hospital a few migrations behind is NOT a hospital that is down. It
 * answers, it serves, it signs people in — and then throws "no such table" the
 * first time anyone opens a page that uses something newer. Measured on this
 * deployment: seven of eight hospitals were eight migrations behind while the
 * console reported "All clear — every registered hospital has a verified host
 * and an applied schema", because an APPLIED schema and a CURRENT one are not
 * the same claim and nothing had ever checked the second one.
 *
 * That is a worse failure than a stall. A stalled hospital returns a clean 404
 * that says "not routed here"; a behind one returns a 500 from the middle of a
 * clinical workflow, which reads as a bug in the application.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ONE CONNECTION PER HOSPITAL, AND NO TRANSACTION
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `states()` opens every hospital's database. There is no transaction and no
 * collector around the reads for the same reason `HospitalDirectory` has none:
 * that shape exists to keep a write and its events from disagreeing, and these
 * are SELECTs. `migrate()` is the one write here, and its atomicity belongs to
 * the migration engine — a transaction opened out here would be the wrong
 * boundary, because a migration run is many statements the engine already
 * brackets per migration.
 */
final readonly class HospitalSchemaService implements HospitalSchemaContract
{
    public function __construct(
        private HospitalRegistryRepository $registry,
        private TenantConnectionResolverContract $connections,
        private TenantSchemaRepository $ledger,
        private HospitalMigrator $migrator,
    ) {
    }

    /**
     * @return array<string, SchemaState>
     */
    public function states(): array
    {
        $template = $this->templateMigrations();
        $states   = [];

        foreach ($this->registry->all() as $hospital) {
            $states[$hospital->tenantId] = $this->measure($hospital, $template);
        }

        return $states;
    }

    public function stateFor(string $tenantId): SchemaState
    {
        $hospital = $this->registry->byTenantId($tenantId);

        if ($hospital === null) {
            return SchemaState::unreachable($tenantId, 'no such hospital');
        }

        return $this->measure($hospital, $this->templateMigrations());
    }

    public function migrate(string $tenantId): int
    {
        $applied = $this->migrator->migrate($tenantId, $this->templatePath());

        // Drop the warm handle. Tenancy caches an open connection per tenant
        // and the schema just changed underneath it; the resolver's own
        // docblock names a control-plane change as exactly when to do this.
        $this->connections->invalidate($tenantId);

        return $applied;
    }

    /**
     * @param list<string> $template
     */
    private function measure(Hospital $hospital, array $template): SchemaState
    {
        // Asked of the registry, not of the connection: the resolver refuses a
        // non-active tenant with an exception whose message is about routing,
        // while `stalledBecause()` is the sentence written for an operator.
        if ($hospital->status !== Hospital::ACTIVE) {
            return SchemaState::unreachable($hospital->tenantId, $hospital->stalledBecause());
        }

        try {
            $applied = $this->ledger->appliedMigrations(
                $this->connections->for($hospital->tenantId),
            );
        } catch (\Throwable $e) {
            // Caught per hospital, never allowed to escape: one database with
            // rotated credentials must not blank the page that reports it.
            return SchemaState::unreachable($hospital->tenantId, self::reason($e));
        }

        $applied = array_flip($applied);
        $pending = array_values(array_filter(
            $template,
            static fn(string $name): bool => !isset($applied[$name]),
        ));

        return SchemaState::measured(
            $hospital->tenantId,
            \count($template) - \count($pending),
            $pending,
        );
    }

    /**
     * Every migration the clinical template ships, in order.
     *
     * Sorted by filename, which for LetMigrate's `YYYY_MM_DD_NNNNNN_name`
     * convention is chronological order — the order the engine will apply them
     * in, so the list an operator reads matches what is about to happen.
     *
     * @return list<string>
     */
    private function templateMigrations(): array
    {
        $files = glob($this->templatePath() . '/*.php');

        if ($files === false) {
            return [];
        }

        $names = array_map(
            // Without `.php`, because that is the form the ledger stores —
            // confirmed against a live `let_migrations`, not inferred.
            static fn(string $path): string => basename($path, '.php'),
            $files,
        );

        sort($names);

        return array_values($names);
    }

    private function templatePath(): string
    {
        return base_path('database/tenant-template');
    }

    /**
     * The shortest true sentence about why a database could not be read.
     *
     * Tenancy's exceptions already carry an operator-facing message (unknown
     * tenant, suspended, circuit breaker open); a driver error does not, and
     * its full text can be a paragraph of DSN. One line either way, because
     * this lands in a table cell.
     */
    private static function reason(\Throwable $e): string
    {
        $message = trim($e->getMessage());

        if ($message === '') {
            return $e::class;
        }

        $firstLine = strtok($message, "\n");
        $message   = $firstLine === false ? $message : $firstLine;

        return mb_strlen($message) > 160 ? mb_substr($message, 0, 157) . '…' : $message;
    }
}
