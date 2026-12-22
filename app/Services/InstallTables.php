<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Enumerators\UserRanksEnumerator;
use Illuminate\Support\Facades\DB;

/**
 * The tables of the web installer: those with the prefix the operator
 * chose, or every table of the database when there is no prefix.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class InstallTables
{
    /**
     * Names with the prefix.
     *
     * @return list<string>
     */
    public function existing(): array
    {
        $connection = DB::connection();
        $prefix = $connection->getTablePrefix();

        return array_values(array_filter(
            array_column($connection->getSchemaBuilder()->getTables($connection->getDatabaseName()), 'name'),
            static fn (string $table): bool => str_starts_with($table, $prefix)
        ));
    }

    /**
     * Whether the game's tables stand and are filled: the options are
     * written last.
     */
    public function complete(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable('options') && DB::table('options')->exists();
    }

    public function hasPlayers(): bool
    {
        return DB::table('users')->exists();
    }

    public function hasAdmin(): bool
    {
        return DB::table('users')->where('authlevel', UserRanksEnumerator::ADMIN)->exists();
    }

    public function drop(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $prefix = strlen($connection->getTablePrefix());

        $schema->withoutForeignKeyConstraints(function () use ($schema, $prefix): void {
            foreach ($this->existing() as $table) {
                // drop() puts the prefix on again
                $schema->drop(substr($table, $prefix));
            }
        });
    }
}
