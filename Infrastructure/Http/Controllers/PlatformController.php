<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\HospitalPlatform\API\Contracts\HospitalDirectoryContract;

/**
 * The control plane's machine-readable probe. Central domains only — see proj.json.
 *
 * The HTML page that used to live here is now
 * `Hms\Infrastructure\Http\PlatformController` in the project: a plugin cannot
 * reach a project class, so rendering it here meant carrying a second copy of
 * the page chrome that drifted out of step with the other two faces. A JSON
 * probe has no chrome to share, so it stays with the domain it reports on.
 */
final readonly class PlatformController
{
    public function __construct(
        private HospitalDirectoryContract $hospitals,
    ) {
    }

    /** Counts for a monitor: 200 while every hospital is serving, 503 otherwise. */
    public function status(Request $request): Response
    {
        $summary = $this->hospitals->summary();

        return Response::json([
            'service'   => 'hospital-cloud',
            'hospitals' => $summary,
            'healthy'   => $summary['stalled'] === 0,
        ], $summary['stalled'] === 0 ? 200 : 503);
    }
}
