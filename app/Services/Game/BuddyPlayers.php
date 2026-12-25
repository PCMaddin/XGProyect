<?php

declare(strict_types=1);

namespace App\Services\Game;

use Illuminate\Support\Facades\DB;

/**
 * The players on a player's buddy list and in the requests, all at once
 * (it was one query for each).
 */
class BuddyPlayers
{
    /**
     * @return array<int, array<string, mixed>> by the player's id
     */
    public function listOf(int $userId): array
    {
        $ids = DB::table('buddys')->where('buddy_sender', $userId)->pluck('buddy_receiver')
            ->merge(DB::table('buddys')->where('buddy_receiver', $userId)->pluck('buddy_sender'));
        $players = [];

        $rows = DB::table('users AS u')
            ->leftJoin('alliance AS a', 'a.alliance_id', '=', 'u.ally_id')
            ->whereIn('u.id', $ids->unique()->all())
            ->get(['u.id', 'u.name', 'u.galaxy', 'u.system', 'u.planet', 'u.onlinetime', 'a.alliance_id', 'a.alliance_name']);

        foreach ($rows as $row) {
            $players[(int) $row->id] = get_object_vars($row);
        }

        return $players;
    }
}
