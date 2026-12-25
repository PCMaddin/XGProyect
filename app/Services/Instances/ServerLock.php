<?php

declare(strict_types=1);

namespace App\Services\Instances;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Work that runs once at a time on the whole server. The lock belongs to
 * the connection to the base database: MariaDB frees it the moment the
 * process is gone, so work killed by a deployment or a reboot never blocks
 * the next try, and work that takes long never runs twice.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class ServerLock
{
    /** seconds, only where the database has no such locks (sqlite) */
    private const SECONDS = 900;

    /**
     * Runs the work, or returns null when it is running elsewhere.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T|null
     */
    public static function run(string $name, Closure $work): mixed
    {
        $base = DB::connection(InstanceRegistry::CONNECTION);

        if (!in_array($base->getDriverName(), ['mysql', 'mariadb'], true)) {
            $lock = Cache::lock($name, self::SECONDS);

            if (!$lock->get()) {
                return null;
            }

            try {
                return $work();
            } finally {
                $lock->release();
            }
        }

        // names are shared by the whole server and end at 64 characters; the
        // prefix is that of the tick, which universes on older versions
        // lock with the same name
        $name = 'xgp_tick_' . md5($base->getDatabaseName() . '|' . $name);

        if (!in_array($base->scalar('SELECT GET_LOCK(?, 0)', [$name]), [1, '1'], true)) {
            return null;
        }

        try {
            return $work();
        } finally {
            $base->scalar('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
