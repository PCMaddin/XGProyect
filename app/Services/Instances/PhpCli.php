<?php

declare(strict_types=1);

namespace App\Services\Instances;

use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * The php for the command line. In a page PHP_BINARY is php-fpm, which
 * runs no script: what the operators' area starts needs the other one.
 */
final class PhpCli
{
    public static function binary(string $sapi = PHP_SAPI, string $folder = PHP_BINDIR): string
    {
        if ($sapi === 'cli') {
            return PHP_BINARY;
        }

        // Debian keeps several side by side: the one of this version first,
        // plain "php" may be another
        $own = $folder . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        if (is_executable($own)) {
            return $own;
        }

        if (is_executable($folder . '/php')) {
            return $folder . '/php';
        }

        $found = (new PhpExecutableFinder())->find(false);

        return $found !== false ? $found : throw new RuntimeException('There is no php for the command line on this server.');
    }
}
