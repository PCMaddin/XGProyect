<?php

declare(strict_types=1);

namespace App\Services\Instances;

use App\Services\Security\PlayerTrail;
use App\Services\Security\Suspicions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Closed universes for good (xgp:instance:archive): the database is dumped
 * once more, into the backup repository under the tag xgp-archive (the
 * keep rules of the nightly backups never drop it) or into a .sql.gz file,
 * the dump is checked to hold every table, and only then is the database
 * dropped. The universe stays in the registry as archived: the lobby keeps
 * its hall of fame (that lives in the base database). unarchive() brings
 * the database back under its old name, the universe closed again.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class UniverseArchive
{
    private const NAME = '/^[A-Za-z0-9_]{1,64}$/';

    public function __construct(
        private InstanceRegistry $registry,
        private ArchiveStore $store,
    ) {
    }

    /**
     * Days a universe stays closed before the scheduler archives it; 0:
     * never on its own.
     */
    public static function afterDays(): int
    {
        $days = config('instances.archive_after_days');

        return is_numeric($days) ? max(0, (int) $days) : 0;
    }

    /**
     * The closed universes the scheduler archives now.
     *
     * @return list<Instance>
     */
    public function due(int $now): array
    {
        $days = self::afterDays();

        if ($days === 0) {
            return [];
        }

        return array_values(array_filter(
            $this->registry->all(),
            static fn (Instance $instance): bool => $instance->status === Instance::CLOSED && !self::isBase($instance->database) &&
                ($instance->closedAt ?? $instance->endsAt ?? $now) <= $now - $days * 86400,
        ));
    }

    /**
     * Dumps, checks and drops; returns where the dump lies (restic:<id> or
     * file:<path>). Nothing is dropped when anything before fails.
     *
     * @throws RuntimeException
     */
    public function archive(Instance $instance, int $now, ?string $file = null): string
    {
        if ($instance->status !== Instance::CLOSED) {
            throw new RuntimeException('Only a closed universe is archived; ' . $instance->slug . ' is ' . $instance->status . '.');
        }

        $database = self::name($instance->database);

        // an adopted game plays in the base database: the lobby, the
        // operators, all payments and the registry itself lie there too
        if (self::isBase($database)) {
            throw new RuntimeException($instance->slug . ' plays in the base database (' . $database . '), which holds the lobby and the accounts of all universes: it is never archived.');
        }

        $tables = $this->tables($database);

        if ($tables === 0) {
            throw new RuntimeException('The database ' . $database . ' holds no tables: nothing to archive.');
        }

        return ServerLock::run(self::lock($instance), fn (): string => $this->dumpAndDrop($instance, $database, $tables, $now, $file))
            ?? throw new RuntimeException($instance->slug . ' is being archived already.');
    }

    /**
     * Runs cut off before the dump was safe (a reboot, a deployment): the
     * universe stood there as archived, its database was in no nightly
     * backup any more, and no later run took it up. They are closed again.
     *
     * @return list<string> their names
     */
    public function recover(): array
    {
        $recovered = [];

        foreach ($this->registry->all() as $instance) {
            if ($instance->status === Instance::ARCHIVED && $instance->archive === '' && $this->tables(self::name($instance->database)) > 0 &&
                ServerLock::run(self::lock($instance), fn (): bool => self::release($instance)) === true) {
                $recovered[] = $instance->slug;
            }
        }

        return $recovered;
    }

    private function dumpAndDrop(Instance $instance, string $database, int $tables, int $now, ?string $file): string
    {
        // archived before the dump: a refund that arrived while it ran was
        // written into the database that is dropped next. And before
        // anything is deleted: it may have been opened again meanwhile
        if (!self::claim($instance)) {
            throw new RuntimeException($instance->slug . ' is no longer closed, or plays in another database now.');
        }

        try {
            $this->dropTrails($instance, $now);
            $where = $this->store->save($database, $instance->slug, $tables, $file);
        } catch (Throwable $e) {
            self::release($instance);

            throw $e;
        }

        // first the registry (the dump is safe), then the database: should
        // dropping fail, the data is there twice, never nowhere
        $this->registry->update($instance->slug, ['archived_at' => $now, 'archive' => $where]);
        DB::connection(InstanceRegistry::CONNECTION)->statement('DROP DATABASE `' . $database . '`');

        return $where;
    }

    /**
     * Closed to archived, for one run only: from now on payments and pages
     * leave its database alone.
     */
    private static function claim(Instance $instance): bool
    {
        return self::row($instance)->where('status', Instance::CLOSED)->where('database', $instance->database)
            ->update(['status' => Instance::ARCHIVED, 'archive' => '']) === 1;
    }

    /**
     * Closed again: the claim came to nothing, no dump is safe.
     */
    private static function release(Instance $instance): bool
    {
        return self::row($instance)->where('status', Instance::ARCHIVED)->where('archive', '')->update(['status' => Instance::CLOSED]) === 1;
    }

    private static function row(Instance $instance): Builder
    {
        return DB::connection(InstanceRegistry::CONNECTION)->table('instances')->where('slug', $instance->slug);
    }

    private static function lock(Instance $instance): string
    {
        return 'xgp_archive_' . $instance->slug;
    }

    /**
     * The database back under its old name, from where archive() put it;
     * the universe is closed again (its hall of fame is unchanged).
     *
     * @throws RuntimeException
     */
    public function unarchive(Instance $instance): void
    {
        if ($instance->status !== Instance::ARCHIVED) {
            throw new RuntimeException($instance->slug . ' is not archived.');
        }

        // a run cut off before the dump was safe: the database is there still
        if ($instance->archive === '' && in_array($instance->slug, $this->recover(), true)) {
            return;
        }

        $this->store->load($instance->archive, self::name($instance->database));

        // closed as of now: with the old day the scheduler archived it again
        // the same night
        $this->registry->update($instance->slug, ['status' => Instance::CLOSED, 'closed_at' => time(), 'archived_at' => null, 'archive' => '']);
    }

    /**
     * Sign-ins with addresses, sessions and signs of cheating are deleted
     * after a while; in an archive they would stay for good.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function dropTrails(Instance $instance, int $now): void
    {
        app(InstanceContext::class)->runIn($instance, static function () use ($now): void {
            if (Schema::hasTable('login_events') && Schema::hasTable('suspicions')) {
                app(PlayerTrail::class)->prune($now);
                app(Suspicions::class)->prune($now);
                DB::table('sessions')->delete();
            }
        });
    }

    private static function isBase(string $database): bool
    {
        $base = config('database.connections.' . InstanceRegistry::CONNECTION . '.database');

        return is_string($base) && strcasecmp($base, $database) === 0;
    }

    private function tables(string $database): int
    {
        $row = DB::connection(InstanceRegistry::CONNECTION)
            ->selectOne("SELECT COUNT(*) AS tables FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE'", [$database]);

        return is_object($row) && is_numeric($row->tables ?? null) ? (int) $row->tables : 0;
    }

    /**
     * @throws RuntimeException
     */
    private static function name(string $database): string
    {
        if (preg_match(self::NAME, $database) !== 1) {
            throw new RuntimeException('Not a database name: ' . $database);
        }

        return $database;
    }
}
