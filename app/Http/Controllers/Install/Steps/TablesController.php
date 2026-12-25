<?php

declare(strict_types=1);

namespace App\Http\Controllers\Install\Steps;

use App\Services\InstallTables;
use App\Services\Instances\InstanceRegistry;
use Exception;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Artisan;

class TablesController extends BaseController
{
    public function __construct(private readonly InstallTables $tables)
    {
    }

    public function __invoke(Request $request): View | Factory
    {
        $route = $request->route();

        session(['last_step' => $route !== null ? $route->getName() : null]);

        $results = session()->has('db_installed') ? [] : $this->installSteps();

        return view(
            'install.steps.tables',
            [
                'results' => $results,
                'installed' => session()->has('db_installed'),
            ]
        );
    }

    /**
     * Only into a database without tables of this name: what an earlier try
     * of this session left behind is removed first.
     *
     * Security fix: opening the page emptied the whole database, tables of
     * other programs included, and did so again when the session was lost.
     *
     * @return array<string, string>
     */
    private function installSteps(): array
    {
        try {
            if (!$this->prepare()) {
                return [];
            }

            /** @var array<string, string> $results */
            $results = [];
            $commands = [
                'clear_cache' => ['cache:clear', []],
                'prepare_config' => ['config:clear', []],
                'install' => ['migrate:install', []],
                'create' => ['migrate', ['--path' => 'database/migrations/install', '--force' => true]],
                // the install schema is the current state: record the update
                // migrations as run, or the next update runs them again
                'mark_updates' => ['xgp:mark-installed-updates', ['--all' => true]],
                'insert_changelog' => ['db:seed', ['--class' => 'ChangelogTableSeeder', '--force' => true]],
                'insert_languages' => ['db:seed', ['--class' => 'LanguagesTableSeeder', '--force' => true]],
                'insert_options' => ['db:seed', ['--class' => 'OptionsTableSeeder', '--force' => true]],
                // the reports of players, the WAX links and the operators'
                // area: without these tables their pages ended in an error
                'create_central' => ['migrate', ['--database' => InstanceRegistry::CONNECTION, '--path' => 'database/migrations/central', '--force' => true]],
            ];

            foreach ($commands as $key => $command) {
                $exitCode = Artisan::call($command[0], $command[1]);
                $results[$key] = nl2br(Artisan::output());

                // Artisan commands report failures through the exit code without
                // throwing, so an unchecked loop would mark a broken install as a
                // success. Abort and surface the real output instead.
                if ($exitCode !== 0) {
                    session()->flash('danger', __('install/install.error_install'));

                    return $results;
                }
            }

            session(['db_installed' => true]);
            session()->flash('success', __('install/install.success_install'));

            return $results;
        } catch (Exception $e) {
            report($e);
            session()->flash('danger', __('install/install.error_install'));
        }

        return [];
    }

    /**
     * Whether to create the tables now.
     */
    private function prepare(): bool
    {
        if (session()->has('tables_started')) {
            $this->tables->drop();

            return true;
        }

        if ($this->tables->existing() === []) {
            // saved now: the tables can take longer than the request may
            session(['tables_started' => true]);
            session()->save();

            return true;
        }

        // the session got lost between the tables and the first player
        if ($this->tables->complete() && !$this->tables->hasPlayers()) {
            session(['db_installed' => true]);

            return false;
        }

        // the form for the database shows again
        session()->forget('connect_success');
        session()->flash('danger', __('install/install.tables_not_empty'));

        return false;
    }
}
