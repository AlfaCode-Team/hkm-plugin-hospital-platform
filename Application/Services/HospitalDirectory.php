<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use Plugins\HospitalPlatform\API\Contracts\HospitalDirectoryContract;
use Plugins\HospitalPlatform\Domain\Hospital;
use Plugins\HospitalPlatform\Infrastructure\Persistence\HospitalRegistryRepository;

/**
 * APPLICATION LAYER — what this cloud is serving.
 *
 * There is no transaction and no event here because every method reads. The
 * mandatory collector/transaction shape exists to keep a WRITE and the events
 * describing it from disagreeing; wrapping a SELECT in it would be ceremony.
 */
final readonly class HospitalDirectory implements HospitalDirectoryContract
{
    public function __construct(
        private HospitalRegistryRepository $registry,
    ) {
    }

    /** @return list<Hospital> */
    public function all(): array
    {
        return $this->registry->all();
    }

    public function bySlug(string $slug): ?Hospital
    {
        $slug = strtolower(trim($slug));

        return $slug === '' ? null : $this->registry->bySlug($slug);
    }

    /** @return array{total: int, serving: int, stalled: int} */
    public function summary(): array
    {
        $all     = $this->all();
        $serving = 0;

        foreach ($all as $hospital) {
            if ($hospital->isServing()) {
                ++$serving;
            }
        }

        return [
            'total'   => \count($all),
            'serving' => $serving,
            'stalled' => \count($all) - $serving,
        ];
    }
}
