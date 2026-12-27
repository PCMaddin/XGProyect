<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Core\Enumerators\MissionsEnumerator;
use App\Exceptions\NoFreeSlot;
use Illuminate\Support\Facades\DB;

/**
 * Counts a player's fleets again where one is sent, one request at a time.
 * The pages count when they are opened: ten requests at the same moment
 * all found the last slot free and sent ten fleets.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class FleetSlots
{
    /**
     * To be called first in the transaction that writes the fleet: the
     * player stays locked until it ends.
     *
     * @param int|null $expeditions how many expeditions may fly, null for a fleet that is none
     *
     * @throws NoFreeSlot
     */
    public function claim(int $userId, int $fleets, ?int $expeditions = null): void
    {
        DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');

        $flying = DB::table('fleets')->where('fleet_owner', $userId);

        if ((clone $flying)->count() >= $fleets ||
            ($expeditions !== null && $flying->where('fleet_mission', MissionsEnumerator::EXPEDITION)->count() >= $expeditions)) {
            throw new NoFreeSlot('No free fleet slot for player ' . $userId);
        }
    }
}
