<?php

declare(strict_types=1);

namespace App\Services\Operators;

use App\Services\Instances\InstanceRegistry;
use App\Services\Instances\ServerLock;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Backups on another server (config/offsite.php): each database, the base
 * one and every universe's, dumped with mariadb-dump straight into a
 * restic repository (encrypted, only what changed is sent), one snapshot
 * per database tagged db:<name>; old snapshots go by the keep rules. A
 * universe comes back on its own with restore(), into a new database.
 *
 * The shell lines run through DumpShell (values as environment variables,
 * pipefail: a half dump never counts as a backup).
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class OffsiteBackup
{
    public const OK = 'ok';
    public const FAILED = 'failed';
    public const RUNNING = 'running';

    /** seconds after its time before a backup counts as missed */
    private const GRACE = 1800;

    /** backups tried per night */
    private const TRIES = 4;

    public function __construct(private InstanceRegistry $registry, private DumpShell $shell)
    {
    }

    public function configured(): bool
    {
        return self::setting('repository') !== '' && self::setting('password') !== '';
    }

    /**
     * The base database and those of all universes, open or closed (an
     * archived one has its own snapshot and no database any more).
     *
     * @return list<string>
     */
    public function databases(): array
    {
        $databases = [self::connection('database')];

        foreach ($this->registry->withDatabase() as $instance) {
            $databases[] = $instance->database;
        }

        return array_values(array_unique(array_filter($databases, static fn (string $name): bool => $name !== '')));
    }

    /**
     * Backs up every database and drops the snapshots the keep rules no
     * longer want; a run row tells how it went.
     *
     * @return list<string> the databases backed up
     *
     * @throws RuntimeException
     */
    public function run(int $now): array
    {
        return ServerLock::run('xgp_backup', fn (): array => $this->runLocked($now)) ?? throw new RuntimeException('Another backup is running.');
    }

    /**
     * Whether last night's backup is still missing: the server was down or
     * a deployment ended it, which nobody noticed until the next night. A
     * few more tries then, not every hour for good.
     */
    public function missed(int $now): bool
    {
        $due = now()->setTimestamp($now)->setTimeFromTimeString(self::setting('time') ?: '00:00');
        $since = ($due->getTimestamp() > $now ? $due->subDay() : $due)->getTimestamp();
        $runs = $this->runs()->where('started_at', '>=', $since)->pluck('status')->all();

        return $now - $since > self::GRACE && !in_array(self::OK, $runs, true) && count($runs) < self::TRIES;
    }

    /**
     * @return list<string>
     *
     * @throws RuntimeException
     */
    private function runLocked(int $now): array
    {
        if (!$this->configured()) {
            throw new RuntimeException('XGP_BACKUP_REPOSITORY and XGP_BACKUP_PASSWORD are not set.');
        }

        $databases = $this->databases();
        // one the server or a deployment ended: it never said how it went,
        // and with the lock held here it is not running
        $this->runs()->where('status', self::RUNNING)
            ->update(['status' => self::FAILED, 'finished_at' => $now, 'message' => 'Broke off: the process was ended.']);
        $run = $this->runs()->insertGetId(['started_at' => $now, 'status' => self::RUNNING, 'databases' => implode(',', $databases), 'message' => '']);

        try {
            $this->shell->openRepository();
            $failed = $this->dumpAll($databases);

            // without the prune: a night that went wrong takes no old snapshot away
            if ($failed !== []) {
                throw new RuntimeException(implode("\n", $failed));
            }

            $this->shell->run('"$RESTIC" forget --tag xgp --group-by tags --keep-daily "$DAILY" --keep-weekly "$WEEKLY" --keep-monthly "$MONTHLY" --prune --quiet', [
                'DAILY' => (string) max(1, self::number('keep_daily')),
                'WEEKLY' => (string) max(0, self::number('keep_weekly')),
                'MONTHLY' => (string) max(0, self::number('keep_monthly')),
            ]);
        } catch (RuntimeException $e) {
            $this->runs()->where('id', $run)->update(['status' => self::FAILED, 'finished_at' => time(), 'message' => mb_substr($e->getMessage(), 0, 2000)]);

            throw $e;
        }

        $this->runs()->where('id', $run)->update(['status' => self::OK, 'finished_at' => time()]);

        return $databases;
    }

    /**
     * One database that cannot be dumped does not keep the others from
     * their backup. A dump that broke off left a snapshot with half a
     * database, the latest one for a restore: it is taken away again.
     *
     * @param  list<string> $databases
     *
     * @return list<string> what went wrong, per database
     */
    private function dumpAll(array $databases): array
    {
        $failed = [];

        foreach ($databases as $database) {
            $try = 'try:' . bin2hex(random_bytes(6));

            try {
                $this->shell->run(DumpShell::DUMP . ' | "$RESTIC" backup --stdin --stdin-filename "$DB.sql" --tag "$TRY" --host xgproyect --quiet', ['DB' => $database, 'TRY' => $try]);
                $this->shell->run('"$RESTIC" tag --tag "$TRY" --set xgp --set "db:$DB" --quiet', ['DB' => $database, 'TRY' => $try]);
            } catch (RuntimeException $e) {
                $failed[] = $database . ': ' . $e->getMessage();
                $this->forget($try);
            }
        }

        return $failed;
    }

    private function forget(string $tag): void
    {
        try {
            $found = json_decode($this->shell->run('"$RESTIC" snapshots --tag "$TRY" --json', ['TRY' => $tag]), true);

            // by its id: a tag alone removes nothing without a keep rule
            foreach (is_array($found) ? $found : [] as $snapshot) {
                if (is_array($snapshot) && is_string($snapshot['id'] ?? null)) {
                    $this->shell->run('"$RESTIC" forget "$ID" --quiet', ['ID' => $snapshot['id']]);
                }
            }
        } catch (RuntimeException) {
            // without the tag xgp no restore and no list finds it
        }
    }

    /**
     * The snapshots in the repository, newest first.
     *
     * @return list<array{id: string, time: string, database: string}>
     */
    public function snapshots(): array
    {
        $json = json_decode($this->shell->run('"$RESTIC" snapshots --tag xgp --json'), true);
        $snapshots = [];

        foreach (is_array($json) ? $json : [] as $snapshot) {
            if (!is_array($snapshot)) {
                continue;
            }

            $tags = is_array($snapshot['tags'] ?? null) ? $snapshot['tags'] : [];
            $database = '';

            foreach ($tags as $tag) {
                if (is_string($tag) && str_starts_with($tag, 'db:')) {
                    $database = substr($tag, 3);
                }
            }

            $snapshots[] = [
                'id' => is_string($snapshot['short_id'] ?? null) ? $snapshot['short_id'] : '',
                'time' => is_string($snapshot['time'] ?? null) ? $snapshot['time'] : '',
                'database' => $database,
            ];
        }

        usort($snapshots, static fn (array $one, array $other): int => strcmp($other['time'], $one['time']));

        return $snapshots;
    }

    /**
     * Brings a database back into a new one (never over a running universe):
     * from the latest snapshot or a given one.
     *
     * @throws RuntimeException
     */
    public function restore(string $database, string $into, string $snapshot = 'latest'): void
    {
        foreach ([$database, $into] as $name) {
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) !== 1) {
                throw new RuntimeException('Not a database name: ' . $name);
            }
        }

        if (preg_match('/^(latest|[0-9a-f]{8,64})$/', $snapshot) !== 1) {
            throw new RuntimeException('Not a snapshot: ' . $snapshot);
        }

        $base = DB::connection(InstanceRegistry::CONNECTION);

        // raw: the table prefix must not reach information_schema
        if ($base->select('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', [$into]) !== []) {
            throw new RuntimeException('The database ' . $into . ' exists already: restore into a new one.');
        }

        $base->statement('CREATE DATABASE `' . $into . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        try {
            $this->shell->run('"$RESTIC" dump --tag "db:$DB" "$SNAPSHOT" "/$DB.sql" | ' . DumpShell::LOAD, [
                'DB' => $database,
                'INTO' => $into,
                'SNAPSHOT' => $snapshot,
            ]);
        } catch (RuntimeException $e) {
            // a half database would block the next try ("exists already")
            $base->statement('DROP DATABASE `' . $into . '`');

            throw $e;
        }
    }

    /**
     * @return list<object>
     */
    public function latestRuns(int $limit = 30): array
    {
        return array_values($this->runs()->orderByDesc('id')->limit($limit)->get()->all());
    }

    private function runs(): \Illuminate\Database\Query\Builder
    {
        return DB::connection(InstanceRegistry::CONNECTION)->table('backup_runs');
    }

    private static function setting(string $key): string
    {
        $value = config('offsite.' . $key);

        return is_string($value) ? $value : '';
    }

    private static function number(string $key): int
    {
        $value = config('offsite.' . $key);

        return is_int($value) ? $value : 0;
    }

    /**
     * The base database's connection: where the dumps are read from.
     */
    private static function connection(string $key): string
    {
        $value = config('database.connections.' . InstanceRegistry::CONNECTION . '.' . $key);

        return is_scalar($value) ? (string) $value : '';
    }
}
