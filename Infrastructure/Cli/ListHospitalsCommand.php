<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\HospitalPlatform\Application\Services\HospitalDirectory;
use Plugins\HospitalPlatform\Infrastructure\Persistence\HospitalRegistryRepository;

/**
 * hospital:list — every hospital on this cloud, and whether it can be reached.
 *
 * Exits non-zero when one is registered but unreachable. That is the condition
 * worth a deploy gate: a hospital whose host was never verified is invisible to
 * routing, and the only symptom is a 404 that looks exactly like a DNS mistake.
 */
final class ListHospitalsCommand extends AbstractCommand
{
    public function __construct(
        private readonly DatabasePort $central,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'hospital:list';
        $this->description = 'List the hospitals this cloud serves';
    }

    protected function handle(): int
    {
        $directory = new HospitalDirectory(new HospitalRegistryRepository($this->central));
        $hospitals = $directory->all();

        $this->section('Hospitals');

        if ($hospitals === []) {
            $this->warning('None registered yet. Add one with `hospital:add --name=… --slug=…`.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($hospitals as $hospital) {
            $rows[] = [
                $hospital->slug,
                $hospital->name,
                $hospital->driver,
                $hospital->hosts === [] ? '—' : implode(', ', $hospital->hosts),
                $hospital->isServing() ? 'serving' : $hospital->stalledBecause(),
            ];
        }

        $this->table()
            ->headers(['slug', 'name', 'driver', 'hosts', 'state'])
            ->rows($rows)
            ->render();

        $summary = $directory->summary();
        $this->newLine();

        if ($summary['stalled'] > 0) {
            $this->error(
                "{$summary['stalled']} of {$summary['total']} hospital(s) cannot be reached — see the state column.",
            );

            return self::FAILURE;
        }

        $this->success("{$summary['serving']} hospital(s) serving.");

        return self::SUCCESS;
    }
}
