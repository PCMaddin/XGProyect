<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Core\GameObjects\GameObjectInterface;
use App\Core\GameObjects\GameObjectRegistry;
use App\Models\BuildingQueue;
use App\Models\Fleets;
use App\Models\Planets;
use App\Models\Preferences;
use App\Models\ResearchQueue;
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
        private PlanetUpkeep $upkeep,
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
     * Only what still runs: an order finished on a colony not looked at
     * since, or one of an abandoned planet, kept the player from it.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function isEmpireActive(User $user): bool
    {
        if (Fleets::where('fleet_owner', $user->id)->exists()) {
            return true;
        }

        $planets = Planets::where('planet_user_id', $user->id)->where('planet_destroyed', 0);
        $now = time();

        if (BuildingQueue::whereIn('planet_id', (clone $planets)->select('planet_id'))->where('end_time', '>', $now)->exists() ||
            ResearchQueue::where('user_id', $user->id)->where('end_time', '>', $now)->exists()) {
            return true;
        }

        $shipyards = (clone $planets)->where('planet_b_hangar_id', '<>', '');

        if ($shipyards->doesntExist()) {
            return false;
        }

        // what the shipyards finished meanwhile
        $this->upkeep->settleAll($user->id);

        return $shipyards->exists();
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
            // a colony not looked at for a day lost that day: its mines would
            // count from the last look with the 0 % set here
            $this->upkeep->settleAll($user->id);
            $preferences->update(['preference_vacation_mode' => time()]);
            Planets::where('planet_user_id', $user->id)->update($this->producerPercents(0));
        });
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
