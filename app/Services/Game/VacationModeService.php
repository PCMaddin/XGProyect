<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Core\GameObjects\GameObjectInterface;
use App\Core\GameObjects\GameObjectRegistry;
use App\Libraries\UpdatesLibrary;
use App\Models\Fleets;
use App\Models\Planets;
use App\Models\Preferences;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Vacation mode: production stops while it is on; it can be switched on
 * only while no fleet flies and nothing is built, and off after two days.
 */
class VacationModeService
{
    public function __construct(
        private GameObjectRegistry $registry,
    ) {
    }

    public function isActive(Preferences $preferences): bool
    {
        return (int) $preferences->preference_vacation_mode > 0;
    }

    public function canBeRemoved(Preferences $preferences): bool
    {
        return ((int) $preferences->preference_vacation_mode + ONE_DAY * 2) < time();
    }

    /**
     * A fleet is underway, or a building, research or shipyard order runs.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function isEmpireActive(User $user): bool
    {
        return Fleets::where('fleet_owner', $user->id)->exists() ||
            Planets::where('planet_user_id', $user->id)
                ->where(function ($query): void {
                    $query->where('planet_b_building', '<>', 0)
                        ->orWhere('planet_b_tech', '<>', 0)
                        ->orWhere('planet_b_hangar', '<>', 0)
                        ->orWhere('planet_b_hangar_id', '<>', '');
                })
                ->exists();
    }

    /**
     * End the vacation mode when allowed, or start it when the empire is idle.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function toggle(User $user, Preferences $preferences): void
    {
        if ($this->isActive($preferences)) {
            if ($this->canBeRemoved($preferences)) {
                DB::transaction(function () use ($user, $preferences): void {
                    $preferences->update(['preference_vacation_mode' => null]);
                    Planets::where('planet_user_id', $user->id)
                        ->update($this->producerPercents(10) + ['planet_last_update' => time()]);
                });
            }

            return;
        }

        if ($this->isEmpireActive($user)) {
            return;
        }

        DB::transaction(function () use ($user, $preferences): void {
            $this->settleProduction($user);
            $preferences->update(['preference_vacation_mode' => time()]);
            Planets::where('planet_user_id', $user->id)->update($this->producerPercents(0));
        });
    }

    /**
     * What every planet produced until now: a colony not looked at for a day
     * lost that day, as its mines count from the last look with the 0 % set
     * here.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function settleProduction(User $user): void
    {
        $owner = (array) DB::table('users AS u')
            ->join('research AS r', 'r.research_user_id', '=', 'u.id')
            ->join('premium AS pr', 'pr.premium_user_id', '=', 'u.id')
            ->join('preferences AS pref', 'pref.preference_user_id', '=', 'u.id')
            ->leftJoin('alliance AS a', 'a.alliance_id', '=', 'u.ally_id')
            ->where('u.id', $user->id)
            ->first(['u.*', 'r.*', 'pr.*', 'pref.preference_vacation_mode', 'a.alliance_class']);

        $planets = DB::table('planets AS p')
            ->join('buildings AS b', 'b.building_planet_id', '=', 'p.planet_id')
            ->join('defenses AS d', 'd.defense_planet_id', '=', 'p.planet_id')
            ->join('ships AS s', 's.ship_planet_id', '=', 'p.planet_id')
            ->where('p.planet_user_id', $user->id)
            ->get();

        foreach ($owner === [] ? [] : $planets as $planet) {
            $row = (array) $planet;
            UpdatesLibrary::updatePlanetResources($owner, $row, time());
        }
    }

    /**
     * The production percentage columns of all producers, set to $level (0-10).
     *
     * @return array<string, int>
     */
    public function producerPercents(int $level): array
    {
        return $this->registry->producers()
            ->mapWithKeys(fn (GameObjectInterface $object) => [
                'planet_' . $object->getName() . '_percent' => $level,
            ])
            ->all();
    }
}
