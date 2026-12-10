<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\API\Contracts;

use Plugins\HospitalPlatform\Domain\Hospital;

/**
 * The published view of this cloud's hospitals.
 *
 * READ-ONLY on purpose. Provisioning a hospital creates a database and writes
 * credentials, and there is exactly one path to it — the `hospital:add`
 * command, run by a person at a terminal who can see what it is about to do.
 * Publishing a `create()` here would make that reachable from any module that
 * declares `hospital.platform` in its requires[], which is a much larger
 * surface than the operation deserves.
 */
interface HospitalDirectoryContract
{
    /**
     * Every hospital in the registry, newest first.
     *
     * @return list<Hospital>
     */
    public function all(): array;

    /** One hospital by its slug, or null. */
    public function bySlug(string $slug): ?Hospital;

    /**
     * Counts for a status line: total, serving, and stalled.
     *
     * @return array{total: int, serving: int, stalled: int}
     */
    public function summary(): array;
}
