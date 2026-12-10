<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\API\Contracts;

use Plugins\HospitalPlatform\Domain\SchemaState;

/**
 * How far behind each hospital's database is, and the one action that fixes it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS NOT A METHOD ON HospitalDirectoryContract
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The directory reads ONE database — the central registry — and every method on
 * it is a single cheap query. Everything here OPENS EVERY HOSPITAL'S OWN
 * DATABASE, one connection per hospital, and `migrate()` writes DDL to them.
 * Folding that into the listing contract would mean a caller that wants a list
 * of names cannot tell from the type whether it is about to make one query or
 * forty connections, and a read-only consumer could not be handed the directory
 * without also handing it a schema migrator.
 *
 * Same reason `HospitalProvisioningContract` is separate: the narrow read is the
 * one most callers want, and the expensive or destructive thing asks for itself
 * by name.
 */
interface HospitalSchemaContract
{
    /**
     * Drift for every registered hospital, keyed by tenant id.
     *
     * NEVER THROWS for a single bad hospital: one unreachable database returns
     * an unreachable SchemaState and the rest are still measured. The fleet
     * page asks this of all of them at once, and one hospital with rotated
     * credentials must not blank the page that would have told you so.
     *
     * @return array<string, SchemaState>
     */
    public function states(): array;

    /** Drift for one hospital. Unreachable is a state, not an exception. */
    public function stateFor(string $tenantId): SchemaState;

    /**
     * Apply every pending template migration to one hospital.
     *
     * Returns how many ran — 0 when it was already current, which is a success,
     * not a failure. Stamps `tenants.schema_version` exactly as Tenancy's
     * `tenants:migrate` does (previous + 1), so the two never disagree about
     * what the fleet is on.
     *
     * @throws \DomainException  the hospital is unknown, or not active
     * @throws \RuntimeException the migration itself failed
     */
    public function migrate(string $tenantId): int;
}
