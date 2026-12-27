<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\Enumerators\UserRanksEnumerator as UserRanks;
use App\Models\User;

/**
 * Who of the staff may do what to whom. The permission matrix only says
 * which pages a rank opens; without these two rules a game operator with
 * the page of the players could make an admin of an account of their own,
 * or take over an admin's.
 */
final class StaffRanks
{
    /**
     * An admin changes anybody, everyone else only players and staff below
     * their own rank.
     */
    public static function mayChange(User $actor, User $target): bool
    {
        $rank = (int) $actor->authlevel;

        return $rank === UserRanks::ADMIN || ($rank > UserRanks::PLAYER && (int) $target->authlevel < $rank);
    }

    /**
     * Nobody hands out a rank above their own.
     */
    public static function mayGrant(User $actor, int $rank): bool
    {
        return $rank >= UserRanks::PLAYER && $rank <= (int) $actor->authlevel;
    }
}
