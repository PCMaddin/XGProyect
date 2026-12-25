<?php

declare(strict_types=1);

namespace App\Services\Instances;

use App\Services\Operators\DumpShell;
use App\Services\Operators\OffsiteBackup;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Where the dumps of archived universes lie: in the backup repository
 * under the tag xgp-archive, or in a .sql.gz file. A dump counts only once
 * it holds every table.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class ArchiveStore
{
    public function __construct(private OffsiteBackup $backup, private DumpShell $shell)
    {
    }

    /**
     * Returns where the dump lies: restic:<id> or file:<path>.
     *
     * @throws RuntimeException
     */
    public function save(string $database, string $slug, int $tables, ?string $file): string
    {
        return $file === null ? $this->toRepository($database, $slug, $tables) : $this->toFile($database, $file, $tables);
    }

    /**
     * Brings the database back under its name.
     *
     * @throws RuntimeException
     */
    public function load(string $archive, string $database): void
    {
        [$kind, $place] = array_pad(explode(':', $archive, 2), 2, '');

        match ($kind) {
            'restic' => $this->backup->restore($database, $database, $place),
            'file' => $this->fromFile($place, $database),
            default => throw new RuntimeException('Where the archive of ' . $database . ' lies is not known.'),
        };
    }

    /**
     * @throws RuntimeException
     */
    private function toRepository(string $database, string $slug, int $tables): string
    {
        if (!$this->backup->configured()) {
            throw new RuntimeException('No backup server (XGP_BACKUP_REPOSITORY, XGP_BACKUP_PASSWORD): archive into a file with --file=.');
        }

        $this->shell->openRepository();
        $output = $this->shell->run(DumpShell::DUMP . ' | "$RESTIC" backup --stdin --stdin-filename "$DB.sql" --tag xgp-archive --tag "db:$DB" --tag "universe:$SLUG" --host xgproyect --json', [
            'DB' => $database,
            'SLUG' => $slug,
        ]);
        $snapshot = self::snapshotId($output);
        $found = $this->shell->run('"$RESTIC" dump "$SNAPSHOT" "/$DB.sql" | grep -c "^CREATE TABLE" || true', ['DB' => $database, 'SNAPSHOT' => $snapshot]);
        self::check($database, $tables, $found);

        return 'restic:' . $snapshot;
    }

    /**
     * @throws RuntimeException
     */
    private function toFile(string $database, string $file, int $tables): string
    {
        if ($file === '' || file_exists($file) || !is_dir(dirname($file))) {
            throw new RuntimeException('The file must be new, in a folder that exists: ' . $file);
        }

        // the web server serves everything under public/: the whole universe would be a download
        if (str_starts_with((string) realpath(dirname($file)) . DIRECTORY_SEPARATOR, (string) realpath(public_path()) . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Not under public/, the web server would serve it: ' . $file);
        }

        if (self::goesWithTheContainer(dirname($file))) {
            throw new RuntimeException('Not in the container itself, the file would be gone with the next update: name one under ' . storage_path('app/backups') . '.');
        }

        $this->shell->run(DumpShell::DUMP . ' | gzip > "$FILE"', ['DB' => $database, 'FILE' => $file]);
        $found = $this->shell->run('gzip -dc "$FILE" | grep -c "^CREATE TABLE" || true', ['FILE' => $file]);
        self::check($database, $tables, $found);

        return 'file:' . realpath($file);
    }

    /**
     * In Docker only what is mounted outlives the container; its own files
     * lie on the same device as its root.
     */
    public static function goesWithTheContainer(string $folder, string $mark = '/.dockerenv', string $root = '/'): bool
    {
        $of = stat($folder);
        $own = stat($root);

        return is_file($mark) && $of !== false && $own !== false && $of['dev'] === $own['dev'];
    }

    /**
     * @throws RuntimeException
     */
    private function fromFile(string $file, string $database): void
    {
        if (!is_file($file)) {
            throw new RuntimeException('The archive file is missing: ' . $file);
        }

        self::create($database);

        try {
            $this->shell->run('gzip -dc "$FILE" | ' . DumpShell::LOAD, ['FILE' => $file, 'INTO' => $database]);
        } catch (RuntimeException $e) {
            // a half database would block the next try ("exists already")
            DB::connection(InstanceRegistry::CONNECTION)->statement('DROP DATABASE `' . $database . '`');

            throw $e;
        }
    }

    /**
     * @throws RuntimeException
     */
    private static function create(string $database): void
    {
        $base = DB::connection(InstanceRegistry::CONNECTION);

        // raw: the table prefix must not reach information_schema
        if ($base->select('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', [$database]) !== []) {
            throw new RuntimeException('The database ' . $database . ' exists already.');
        }

        $base->statement('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    /**
     * @throws RuntimeException
     */
    private static function check(string $database, int $tables, string $found): void
    {
        if ((int) trim($found) !== $tables) {
            throw new RuntimeException('The dump of ' . $database . ' holds ' . (int) trim($found) . ' of ' . $tables . ' tables: the database was not dropped.');
        }
    }

    /**
     * The id restic prints in the summary of `backup --json`.
     *
     * @throws RuntimeException
     */
    private static function snapshotId(string $output): string
    {
        foreach (array_reverse(explode("\n", trim($output))) as $line) {
            $message = json_decode($line, true);

            if (is_array($message) && ($message['message_type'] ?? null) === 'summary' && is_string($message['snapshot_id'] ?? null)) {
                return $message['snapshot_id'];
            }
        }

        throw new RuntimeException('restic did not name the snapshot.');
    }
}
