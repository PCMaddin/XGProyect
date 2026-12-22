<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Libraries\Alliance\Ranks;
use App\Models\Alliance;
use App\Models\User;
use App\Services\Game\AllianceService;
use App\Support\Html;
use Illuminate\Support\Facades\DB;

/**
 * Founds alliances and changes their details and members for the admin
 * panel, under the rules of the alliance page.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class AllianceEditor
{
    public function __construct(private readonly AllianceService $alliances)
    {
    }

    /**
     * Found an alliance for a player, under the rules of the alliance page.
     * Whether it was founded: not with an invalid or taken name or tag, and
     * not for a player who does not exist or already is in an alliance.
     */
    public function createAlliance(string $name, string $tag, int $founderId): bool
    {
        if (!$this->validLabel($name, 30) || !$this->validLabel($tag, 8) ||
            $this->alliances->nameTaken($name) || $this->alliances->tagTaken($tag) ||
            User::whereKey($founderId)->where('ally_id', 0)->doesntExist()) {
            return false;
        }

        $this->alliances->found($founderId, $name, $tag, time());

        return true;
    }

    private function validLabel(string $label, int $maxLength): bool
    {
        $length = mb_strlen($label);

        return $length >= 3 && $length <= $maxLength && preg_match(Html::UNSAFE_IN_NAMES, $label) === 0;
    }

    /**
     * Save the alliance's details. A new founder must be one of its members;
     * they swap ranks with the old one, who becomes a newcomer. Whether it
     * was saved.
     *
     * @param array<string, mixed> $details
     */
    public function saveInfo(Alliance $alliance, array $details): bool
    {
        $owner = $details['alliance_owner'] ?? 0;
        $newOwner = is_numeric($owner) ? (int) $owner : 0;
        $oldOwner = (int) $alliance->alliance_owner;

        if ($newOwner === $oldOwner) {
            return $alliance->update($details);
        }

        if (User::whereKey($newOwner)->where('ally_id', $alliance->alliance_id)->doesntExist()) {
            return false;
        }

        DB::transaction(function () use ($alliance, $details, $newOwner, $oldOwner): void {
            $alliance->update($details);
            User::whereKey($oldOwner)->where('ally_id', $alliance->alliance_id)->update(['ally_rank_id' => Ranks::NEWCOMER]);
            User::whereKey($newOwner)->update(['ally_rank_id' => Ranks::FOUNDER]);
        });

        return true;
    }

    /**
     * Remove members from the alliance, not its founder: without one nobody
     * could manage it. Whether they were removed.
     *
     * Bugfix: the ids were not limited to the alliance, so a posted id took
     * any player out of theirs.
     *
     * @param array<int, int> $userIds
     */
    public function removeMembers(Alliance $alliance, array $userIds): bool
    {
        if (in_array((int) $alliance->alliance_owner, $userIds, true)) {
            return false;
        }

        User::whereIn('id', $userIds)->where('ally_id', $alliance->alliance_id)->update([
            'ally_id' => 0,
            'ally_request' => 0,
            'ally_request_text' => '',
            'ally_rank_id' => 0,
        ]);

        return true;
    }

    /**
     * Give members a rank of the alliance. The founder keeps the founder's
     * rank, and nobody else gets it.
     *
     * @param array<int|string, mixed> $memberRanks rank id per user id
     */
    public function saveMemberRanks(Alliance $alliance, array $memberRanks): void
    {
        $ranks = (new Ranks($alliance->alliance_ranks))->getAllRanksAsArray();

        foreach ($memberRanks as $userId => $rank) {
            $rankId = is_numeric($rank) ? (int) $rank : Ranks::FOUNDER;

            if ($rankId === Ranks::FOUNDER || !isset($ranks[$rankId]) || (int) $userId === (int) $alliance->alliance_owner) {
                continue;
            }

            User::whereKey((int) $userId)->where('ally_id', $alliance->alliance_id)->update(['ally_rank_id' => $rankId]);
        }
    }
}
