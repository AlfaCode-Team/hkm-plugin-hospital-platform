<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Domain;

/**
 * DOMAIN LAYER — how far behind one hospital's database is.
 *
 * Zero imports outside Domain/.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS NOT `tenants.schema_version`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `schema_version` is a RUN COUNTER: Tenancy's `tenants:migrate` stamps
 * `previous + 1` each time it applies anything. Two hospitals both reading `1`
 * may be on entirely different schemas — one provisioned last week from a
 * 24-migration template, one provisioned in June from a 16-migration one — and
 * a hospital migrated twice in one afternoon reads `3` while being current.
 * Measured on this deployment: seven hospitals at `1`, one at `2`, and the real
 * difference between them was eight unapplied migrations.
 *
 * So drift is measured by NAME, not by number: the migrations the clinical
 * template ships, minus the ones this hospital's `let_migrations` records.
 * That answers the only question an operator has — *what has not run here* —
 * and it survives a template gaining files, losing them, or being applied out
 * of order.
 */
final readonly class SchemaState
{
    private function __construct(
        public string $tenantId,
        /** How many of the template's migrations this hospital has run. */
        public int $applied,
        /** @var list<string> template migrations this hospital has NOT run, in order */
        public array $pending,
        /** False when the hospital's database could not be opened or read. */
        public bool $reachable,
        /** Why it could not be read, in words an operator can act on. */
        public string $problem,
    ) {
    }

    /** @param list<string> $pending */
    public static function measured(string $tenantId, int $applied, array $pending): self
    {
        return new self($tenantId, $applied, $pending, true, '');
    }

    /**
     * The database could not be opened or read.
     *
     * A first-class state rather than an exception, because the fleet page asks
     * this of every hospital at once: one unreachable database must not blank
     * the page for the other seven. It is also the only place the console ever
     * learns that a hospital's stored credentials have stopped working —
     * otherwise that surfaces at a nurse's first patient lookup.
     */
    public static function unreachable(string $tenantId, string $problem): self
    {
        return new self($tenantId, 0, [], false, $problem);
    }

    public function isCurrent(): bool
    {
        return $this->reachable && $this->pending === [];
    }

    public function isBehind(): bool
    {
        return $this->reachable && $this->pending !== [];
    }

    public function pendingCount(): int
    {
        return \count($this->pending);
    }

    /** One line for a list row. */
    public function summary(): string
    {
        if (!$this->reachable) {
            return 'schema unknown — ' . $this->problem;
        }

        if ($this->pending === []) {
            return 'schema current (' . $this->applied . ' migrations)';
        }

        return $this->pendingCount() === 1
            ? '1 migration not yet applied'
            : $this->pendingCount() . ' migrations not yet applied';
    }
}
