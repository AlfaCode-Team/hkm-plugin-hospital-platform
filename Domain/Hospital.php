<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Domain;

/**
 * DOMAIN LAYER — one hospital, as the control plane knows it.
 *
 * Zero imports outside Domain/. This is the registry's view of a hospital: who
 * it is, where its data lives, and whether it is being served. It deliberately
 * knows nothing clinical — no patients, no branches, no money. Those live
 * inside the hospital's own database and are the Hospital plugin's business.
 *
 * The connection PASSWORD is not here. It is stored encrypted and read only by
 * the Tenancy plugin's resolver at the moment it opens a connection; carrying
 * it through the application in a value object would put it in every stack
 * trace and every `var_dump` of a list page.
 */
final readonly class Hospital
{
    public function __construct(
        public string $tenantId,
        public string $name,
        public string $slug,
        public string $driver,
        public string $database,
        public int $status,
        public int $schemaVersion,
        /** @var list<string> every hostname that resolves to this hospital */
        public array $hosts = [],
    ) {
    }

    /** Mirrors Tenancy's `tenants.status` enum: 1=active, 2=provisioning, 3=suspended, 4=deleted. */
    public const int ACTIVE       = 1;
    public const int PROVISIONING = 2;
    public const int SUSPENDED    = 3;

    public function isServing(): bool
    {
        return $this->status === self::ACTIVE && $this->hosts !== [];
    }

    /**
     * Why this hospital is not answering requests, in words an operator can act
     * on — or an empty string when it is.
     *
     * A registered hospital with no verified host is the failure that costs the
     * most time: everything looks provisioned, and every request to it is a
     * bare 404 from strict tenant routing with nothing in the log to say which
     * step was missed.
     *
     * ── THE REASON ONLY. NEVER THE REMEDY ─────────────────────────────────
     * This used to end "(run tenant:host:add)". That was a REMEDY, and a
     * remedy belongs to whichever surface is showing the sentence, because
     * each one has a different best next step:
     *
     *   · the console has a Register-and-verify form, so pointing an operator
     *     at a terminal was advice that went stale the day that form landed —
     *     and it stayed on screen for every stalled hospital afterwards;
     *   · `hospital:list` IS a terminal, so there the command is the right
     *     answer and it prints its own.
     *
     * A domain object cannot know which of those is reading it, so it states
     * what is true and stops. Adding a remedy back here puts one surface's
     * instructions on all of them.
     */
    public function stalledBecause(): string
    {
        return match (true) {
            $this->status === self::PROVISIONING => 'still provisioning — its database schema was never applied',
            $this->status === self::SUSPENDED    => 'suspended',
            $this->status !== self::ACTIVE       => 'deleted',
            $this->hosts === []                  => 'no verified host — nothing routes to it',
            default                              => '',
        };
    }
}
