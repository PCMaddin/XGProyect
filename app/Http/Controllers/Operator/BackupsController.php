<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operator;

use App\Services\Instances\VersionFetcher;
use App\Services\Operators\OffsiteBackup;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controller as BaseController;

/**
 * The backups on the other server: where they go, when, and how the last
 * runs went. Restoring is done on the command line (xgp:backup:restore).
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class BackupsController extends BaseController
{
    public function __construct(private OffsiteBackup $backup)
    {
    }

    public function index(): View
    {
        $repository = config('offsite.repository');
        $time = config('offsite.time');

        return view('operator.backups', [
            'configured' => $this->backup->configured(),
            // a rest: address can hold a name and a password
            'repository' => VersionFetcher::withoutCredentials(is_string($repository) ? $repository : ''),
            'time' => is_string($time) ? $time : '',
            'databases' => $this->backup->databases(),
            'runs' => $this->backup->latestRuns(),
        ]);
    }
}
