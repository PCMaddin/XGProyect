<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Whose account goes: players who asked for it a week ago, and those who
 * stayed away for a month although they could have played. Not counted as
 * staying away: vacation, a ban, and the time the universe stood still.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class LongAbsence
{
    /** the cleanup comes every six hours; without one for this long nothing ran */
    private const STANDSTILL = 86400;

    public function __construct(private SettingsService $settings)
    {
    }

    /**
     * A universe that was closed, a server that was down, a backup played
     * back or a game switched off: nobody could sign in since the last
     * cleanup, so that time counts for nobody. Without this, opening a
     * universe again after a month deleted nearly all its players.
     */
    public function forgiveStandstill(int $lastCleanup, int $now): void
    {
        $missed = $now - $lastCleanup;

        if ($missed <= 0 || ($missed <= self::STANDSTILL && $this->settings->getBool('game_enable'))) {
            return;
        }

        DB::update(
            'UPDATE ' . DB::getTablePrefix() . 'users
            SET onlinetime = CASE WHEN onlinetime + ? > ? THEN ? ELSE onlinetime + ? END
            WHERE onlinetime > 0 AND onlinetime < ?',
            [$missed, $now, $now, $missed, $now]
        );
    }

    /**
     * @return list<int>
     */
    public function toDelete(int $now): array
    {
        $away = $now - ONE_MONTH;

        $ids = DB::table('users as u')
            ->join('preferences as p', 'p.preference_user_id', '=', 'u.id')
            ->where('u.authlevel', '<>', 3)
            ->where(static fn ($gone) => $gone
                ->where(static fn ($asked) => $asked->where('p.preference_delete_mode', '<>', 0)->where('p.preference_delete_mode', '<', $now - ONE_WEEK))
                ->orWhere(static fn ($absent) => $absent
                    ->where('u.onlinetime', '<>', 0)
                    ->where('u.onlinetime', '<', $away)
                    ->where('u.user_is_bot', 0)
                    ->where(static fn ($playing) => $playing->whereNull('p.preference_vacation_mode')->orWhere('p.preference_vacation_mode', 0))
                    // a banned player cannot sign in, and has a month after it
                    ->whereNotExists(static fn ($ban) => $ban->selectRaw('1')->from('bans')->whereColumn('bans.user_id', 'u.id')
                        ->where(static fn ($running) => $running->whereNull('bans.until')->orWhere('bans.until', '>', date('Y-m-d H:i:s', $away))))))
            ->pluck('u.id')
            ->all();

        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
    }
}
