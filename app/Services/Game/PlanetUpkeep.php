<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Libraries\UpdatesLibrary;
use Illuminate\Support\Facades\DB;

/**
 * Credits what planets produced since they were last looked at: due before
 * anything on them changes how much that is (a level, a percentage) or is
 * paid from it. The planet a page shows is up to date (Users), the others
 * are as the last visit left them.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class PlanetUpkeep
{
    /**
     * One planet, up to a moment in the past or now; false when it is that
     * far already.
     */
    public function settle(int $planetId, int $until): bool
    {
        $planet = DB::table('planets')->where('planet_id', $planetId)->first(['planet_user_id', 'planet_last_update']);

        if ($planet === null || $planet->planet_last_update >= $until || !is_numeric($planet->planet_user_id)) {
            return false;
        }

        $this->update((int) $planet->planet_user_id, $until, $planetId);

        return true;
    }

    /**
     * Every planet of a player, up to now.
     */
    public function settleAll(int $userId): void
    {
        $this->update($userId, time(), null);
    }

    private function update(int $userId, int $until, ?int $planetId): void
    {
        $owner = (array) DB::table('users AS u')
            ->join('research AS r', 'r.research_user_id', '=', 'u.id')
            ->join('premium AS pr', 'pr.premium_user_id', '=', 'u.id')
            ->join('preferences AS pref', 'pref.preference_user_id', '=', 'u.id')
            ->leftJoin('alliance AS a', 'a.alliance_id', '=', 'u.ally_id')
            ->where('u.id', $userId)
            ->first(['u.*', 'r.*', 'pr.*', 'pref.preference_vacation_mode', 'a.alliance_class']);

        if ($owner === []) {
            return;
        }

        $planets = DB::table('planets AS p')
            ->join('buildings AS b', 'b.building_planet_id', '=', 'p.planet_id')
            ->join('defenses AS d', 'd.defense_planet_id', '=', 'p.planet_id')
            ->join('ships AS s', 's.ship_planet_id', '=', 'p.planet_id')
            ->where('p.planet_user_id', $userId)
            ->when($planetId !== null, static fn ($query) => $query->where('p.planet_id', $planetId))
            ->get();

        foreach ($planets as $planet) {
            $row = (array) $planet;
            UpdatesLibrary::updatePlanetResources($owner, $row, $until);
        }
    }
}
