<?php

declare(strict_types=1);

namespace App\Services\Instances;

use Illuminate\Contracts\Console\Kernel as Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The game in the base database as the web installer sets it up, with an
 * administrator, for servers set up from the command line (containers).
 */
class GameInstaller
{
    public function __construct(
        private Artisan $artisan,
        private AdminAccount $admins,
        private InstanceProvisioner $provisioner,
    ) {
    }

    /**
     * Whether the base database holds a game. The table of the migrations
     * alone does not say so: every start of the container brings the tables
     * of the universes and operators up to date (xgp:versions:sync), also
     * before the first installation.
     */
    public function installed(): bool
    {
        $schema = DB::connection()->getSchemaBuilder();

        return $schema->hasTable('migrations') && $schema->hasTable('options');
    }

    /**
     * False when the database holds a game already: nothing is changed.
     * Only into a database without tables or with those of the universes and
     * operators: what a failed installation added is removed again, so the
     * next attempt starts clean.
     */
    public function install(string $adminName, string $adminEmail, string $adminPassword): bool
    {
        if ($this->installed()) {
            return false;
        }

        $before = $this->tables();
        $migrations = $before === [] ? [] : $this->centralMigrations();

        if ($before !== [] && $migrations === []) {
            throw new RuntimeException('The database holds tables but no game: install into an empty database.');
        }

        try {
            foreach (InstanceProvisioner::INSTALL as [$command, $parameters]) {
                if ($command !== 'migrate:install' || $migrations === []) {
                    $this->run($command, $parameters);
                }
            }

            // the options were read before the seeders wrote them
            app()->forgetScopedInstances();
            $this->admins->create($adminName, $adminEmail, $adminPassword);
            $this->provisioner->prepareRegistry();
        } catch (Throwable $e) {
            $this->undo($before, $migrations);

            throw $e;
        }

        return true;
    }

    /**
     * The migrations that ran, if they are those of the universes and
     * operators and no others; else none.
     *
     * @return list<string>
     */
    private function centralMigrations(): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('migrations')) {
            return [];
        }

        $ran = [];

        foreach (DB::table('migrations')->pluck('migration') as $name) {
            if (!is_string($name) || !is_file(database_path('migrations/central/' . $name . '.php'))) {
                return [];
            }

            $ran[] = $name;
        }

        return $ran;
    }

    /**
     * Removes what a failed installation added, nothing else: universes and
     * operators may be registered already.
     *
     * @param list<string> $before
     * @param list<string> $migrations
     */
    private function undo(array $before, array $migrations): void
    {
        if ($before === []) {
            $this->run('db:wipe', ['--force' => true]);

            return;
        }

        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();

        $schema->withoutForeignKeyConstraints(function () use ($connection, $schema, $before): void {
            foreach (array_diff($this->tables(), $before) as $table) {
                // the names come with the prefix, drop() puts it on again
                $schema->drop(substr($table, strlen($connection->getTablePrefix())));
            }
        });
        DB::table('migrations')->whereNotIn('migration', $migrations)->delete();
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        $connection = DB::connection();

        return array_column($connection->getSchemaBuilder()->getTables($connection->getDatabaseName()), 'name');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function run(string $command, array $parameters): void
    {
        if ($this->artisan->call($command, $parameters) !== 0) {
            throw new RuntimeException($command . ' failed: ' . $this->artisan->output());
        }
    }
}
