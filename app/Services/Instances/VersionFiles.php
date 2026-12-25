<?php

declare(strict_types=1);

namespace App\Services\Instances;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The files of a version of the code (Versions): copied into its
 * directory, linked to the settings of this server, deleted.
 */
class VersionFiles
{
    /** not copied into a version's directory: written at runtime, or bound to this checkout */
    private const SKIP = ['storage', 'node_modules', '.git', 'bootstrap/cache/config.php', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php', ...self::SETTINGS];

    /** written on this server and never in git: one file each, linked into every version */
    public const SETTINGS = ['.env', 'config/xgp-db-config.php'];

    /** what a version's directory needs to hold once copied */
    private const STORAGE = ['storage/app/backups', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'];

    /**
     * A file of its own (not a link) that the running checkout links to or
     * has no equal of.
     */
    public function isTheOnlyOne(string $source, string $directory, string $file): bool
    {
        if (is_link($directory . '/' . $file) || !is_file($directory . '/' . $file)) {
            return false;
        }

        $mine = realpath($source . '/' . $file);

        return $mine === false || $mine === realpath($directory . '/' . $file) || file_get_contents($mine) !== file_get_contents($directory . '/' . $file);
    }

    public function holdsFiles(string $directory): bool
    {
        if (!is_dir($directory)) {
            return false;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getFilename() !== '.gitignore') {
                return true;
            }
        }

        return false;
    }

    /**
     * The settings stay one file each: a changed password reaches every
     * version. The web installer writes the second one, git knows neither.
     */
    public static function linkSettings(string $from, string $to): void
    {
        foreach (self::SETTINGS as $file) {
            $real = realpath($from . '/' . $file);

            if ($real === false || file_exists($to . '/' . $file)) {
                continue;
            }

            if (!is_dir(dirname($to . '/' . $file))) {
                mkdir(dirname($to . '/' . $file), 0o750, true);
            }

            symlink($real, $to . '/' . $file);
        }
    }

    /**
     * Copies the code without what is written at runtime, into a temporary
     * directory first: a half copy is never taken for a version.
     */
    public function copy(string $from, string $to, string $release): void
    {
        $this->sweep(dirname($to));

        // the containers of a release share the volume and their pids alike
        $temporary = dirname($to) . '/.copying-' . basename($to) . '-' . bin2hex(random_bytes(6));
        $this->delete($temporary);

        $from = rtrim($from, '/');

        try {
            if (!mkdir($temporary, 0o750, true)) {
                throw new RuntimeException('Cannot create ' . $temporary);
            }

            $this->copyTree($from, $temporary);
        } catch (RuntimeException $e) {
            $this->delete($temporary);

            throw $e;
        }

        $this->finish($from, $temporary, $release);

        $this->putInPlace($temporary, $to);
    }

    /**
     * What copies that were killed left behind, a day later.
     */
    private function sweep(string $folder): void
    {
        foreach ([...glob($folder . '/.copying-*', GLOB_ONLYDIR) ?: [], ...glob($folder . '/.before-*', GLOB_ONLYDIR) ?: []] as $left) {
            // a version without its place back is not thrown away
            if ((int) filemtime($left) < time() - 86400 && (str_contains(basename($left), '.copying-') || $this->replaced($left))) {
                $this->delete($left);
            }
        }
    }

    /**
     * Whether the version this folder held before is there (again).
     */
    private function replaced(string $before): bool
    {
        return is_dir(dirname($before) . '/' . preg_replace('/^\.before-(.+)-[0-9a-f]{12}$/', '$1', basename($before)));
    }

    /**
     * The new copy takes the place of the one there, with its storage
     * folder (logs, sessions and backups written since).
     */
    private function putInPlace(string $temporary, string $to): void
    {
        $before = dirname($to) . '/.before-' . basename($to) . '-' . bin2hex(random_bytes(6));

        if (is_dir($to)) {
            rename($to, $before);

            if (is_dir($before . '/storage')) {
                $this->delete($temporary . '/storage');
                rename($before . '/storage', $temporary . '/storage');
            }
        }

        if (!rename($temporary, $to)) {
            throw new RuntimeException('Cannot move the copy ' . $temporary . ' to ' . $to);
        }

        $this->delete($before);
    }

    /**
     * What a copied version needs besides the code: the storage folders,
     * its release mark, and the settings.
     */
    private function finish(string $from, string $copy, string $release): void
    {
        foreach (self::STORAGE as $directory) {
            if (!is_dir($copy . '/' . $directory)) {
                mkdir($copy . '/' . $directory, 0o770, true);
            }
        }

        file_put_contents($copy . '/.release', $release . "\n");

        self::linkSettings($from, $copy);
    }

    private function copyTree(string $from, string $to): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $file): bool => !in_array(substr($file->getPathname(), strlen($from) + 1), self::SKIP, true),
            ),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }

            $target = $to . substr($file->getPathname(), strlen($from));

            if ($file->isLink()) {
                // public/storage: isDir() follows the link
                symlink((string) readlink($file->getPathname()), $target);
            } elseif ($file->isDir()) {
                mkdir($target, 0o750, true);
            } elseif (!copy($file->getPathname(), $target)) {
                throw new RuntimeException('Cannot copy ' . $file->getPathname() . ' to ' . $target);
            }
        }
    }

    public function delete(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($directory);
    }
}
