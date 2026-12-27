<?php

declare(strict_types=1);

namespace App\Services\Game\Bots;

use App\Enums\AllianceClass;
use App\Services\Game\AllianceClassService;
use App\Services\Game\AllianceService;
use App\Support\Concerns\ReadsMixedValues;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Alliances among bots, through the alliance page's own operations: a bot
 * without an alliance applies to the nearest bot alliance with room (one of
 * its members lives in the same galaxy at most 50 systems away; three
 * members at most, applications included) or, if there is none but another
 * bot without an alliance lives that close, founds one and takes
 * applications. The founder accepts bots and declines
 * players, so bots and players never share an alliance, and chooses the
 * warrior class once the first choice is free.
 *
 * Also answers who a bot's allies are, for {@see BotCoordinator}.
 */
class BotAlliance
{
    use ReadsMixedValues;

    /** systems between two members' home planets */
    private const RANGE = 50;

    /** members, applications included */
    private const MAX_MEMBERS = 3;

    private const APPLICATION = 'Neighbours should stand together.';

    public function __construct(
        private AllianceService $alliances,
        private AllianceClassService $classes,
    ) {
    }

    /**
     * One step a turn: answer applications as founder, wait for an answer,
     * apply or found.
     */
    public function act(int $botId, int $now): void
    {
        $bot = $this->bot($botId);

        if ($bot === null) {
            return;
        }

        $allyId = self::asInt($bot['ally_id'] ?? 0);
        $request = self::asInt($bot['ally_request'] ?? 0);

        if ($allyId !== 0) {
            $this->lead($botId, $allyId, $now);

            return;
        }

        if ($request !== 0) {
            // the alliance is gone, closed or full: try another one
            if (!in_array($request, $this->joinable($bot), true)) {
                $this->alliances->withdraw($botId);
            }

            return;
        }

        $nearest = $this->joinable($bot)[0] ?? null;

        if ($nearest !== null) {
            $this->alliances->apply($botId, $nearest, self::APPLICATION, $now);

            return;
        }

        if ($this->hasLonelyNeighbour($bot)) {
            $this->found($bot, $now);
        }
    }

    /**
     * The other members of the bot's alliance.
     *
     * @param array<string, mixed> $user
     *
     * @return list<int>
     */
    public function allies(array $user): array
    {
        $allyId = self::asInt($user['ally_id'] ?? 0);

        if ($allyId === 0) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $id): int => self::asInt($id),
            DB::table('users')->where('ally_id', $allyId)->where('id', '<>', self::asInt($user['id'] ?? 0))->pluck('id')->all()
        ));
    }

    /**
     * The founder accepts bots while there is room and declines the rest.
     */
    private function lead(int $botId, int $allyId, int $now): void
    {
        $alliance = DB::table('alliance')->where('alliance_id', $allyId)->where('alliance_owner', $botId)->first();

        if ($alliance === null) {
            return;
        }

        $members = DB::table('users')->where('ally_id', $allyId)->count();

        foreach (DB::table('users')->where('ally_request', $allyId)->orderBy('ally_register_time')->get(['id', 'user_is_bot']) as $applicant) {
            $accept = (bool) $applicant->user_is_bot && $members < self::MAX_MEMBERS;

            if ($this->alliances->answer(self::asInt($applicant->id), $allyId, $accept) && $accept) {
                $members++;
            }
        }

        if ($this->classes->classOf($allyId) === AllianceClass::None && $this->classes->priceOf($allyId, $now) === 0) {
            $this->classes->choose($allyId, $botId, AllianceClass::Warrior, $now);
        }
    }

    /**
     * Open bot alliances with room and a member nearby, the nearest first.
     *
     * @param array<string, mixed> $bot
     *
     * @return list<int>
     */
    private function joinable(array $bot): array
    {
        $distances = [];

        foreach ($this->neighbours($bot, static fn (Builder $users) => $users->where('u.ally_id', '<>', 0)->orWhere('u.ally_request', '<>', 0)) as $neighbour) {
            $allyId = self::asInt($neighbour['ally_id'] ?? 0) ?: self::asInt($neighbour['ally_request'] ?? 0);
            $distances[$allyId] = min($distances[$allyId] ?? PHP_INT_MAX, $this->distance($bot, $neighbour));
        }

        $distances = array_intersect_key($distances, $this->withRoom(array_keys($distances), self::asInt($bot['id'] ?? 0)));
        ksort($distances);
        asort($distances);

        return array_keys($distances);
    }

    /**
     * Those of the alliances that take applications and have only bots, and
     * fewer than the most, without the asking bot; keyed by id.
     *
     * @param list<int> $alliances
     *
     * @return array<int, true>
     */
    private function withRoom(array $alliances, int $botId): array
    {
        $open = [];

        foreach (DB::table('alliance')->whereIn('alliance_id', $alliances)->where('alliance_request_notallow', 1)->pluck('alliance_id') as $id) {
            $open[self::asInt($id)] = 0;
        }

        $members = DB::table('users')
            ->where(static fn (Builder $users) => $users->whereIn('ally_id', array_keys($open))->orWhereIn('ally_request', array_keys($open)))
            ->where('id', '<>', $botId)
            ->get(['ally_id', 'ally_request', 'user_is_bot']);

        foreach ($members as $member) {
            $allyId = self::asInt($member->ally_id);
            // a player in it closes the alliance for bots
            $open[isset($open[$allyId]) ? $allyId : self::asInt($member->ally_request)] += (bool) $member->user_is_bot ? 1 : self::MAX_MEMBERS;
        }

        return array_fill_keys(array_keys(array_filter($open, static fn (int $count): bool => $count < self::MAX_MEMBERS)), true);
    }

    /**
     * Another bot without an alliance or application lives nearby.
     *
     * @param array<string, mixed> $bot
     */
    private function hasLonelyNeighbour(array $bot): bool
    {
        return $this->neighbours($bot, static fn (Builder $users) => $users->where('u.ally_id', 0)->where('u.ally_request', 0)) !== [];
    }

    /**
     * The other bots with their home planet near the bot's. The database
     * picks them: every turn of a bot read the members of every open
     * alliance, one query each, and all bots without one.
     *
     * @param array<string, mixed>       $bot
     * @param callable(Builder): mixed $filter
     *
     * @return list<array<string, mixed>>
     */
    private function neighbours(array $bot, callable $filter): array
    {
        $system = self::asInt($bot['planet_system'] ?? 0);

        return $this->homes(static fn (Builder $users) => $users
            ->where('u.user_is_bot', true)
            ->where('u.id', '<>', self::asInt($bot['id'] ?? 0))
            ->where('p.planet_galaxy', self::asInt($bot['planet_galaxy'] ?? 0))
            ->whereBetween('p.planet_system', [$system - self::RANGE, $system + self::RANGE])
            ->where(static fn (Builder $users) => $filter($users)));
    }

    /**
     * A tag and name after the founder's home system, open for applications.
     *
     * @param array<string, mixed> $bot
     */
    private function found(array $bot, int $now): void
    {
        $base = self::asInt($bot['planet_galaxy'] ?? 0) . '-' . self::asInt($bot['planet_system'] ?? 0);

        foreach (array_merge([''], range('a', 'z')) as $suffix) {
            $tag = 'B' . $base . $suffix;
            $name = 'Bots ' . $base . $suffix;

            if (!$this->alliances->tagTaken($tag) && !$this->alliances->nameTaken($name)) {
                $this->alliances->openForApplications($this->alliances->found(self::asInt($bot['id'] ?? 0), $name, $tag, $now));

                return;
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function bot(int $botId): ?array
    {
        return $this->homes(fn ($users) => $users->where('u.id', $botId)->where('u.user_is_bot', true))[0] ?? null;
    }

    /**
     * Users with the coordinates of their home planet.
     *
     * @param callable(Builder): mixed $filter
     *
     * @return list<array<string, mixed>>
     */
    private function homes(callable $filter): array
    {
        $query = DB::table('users AS u')
            ->join('planets AS p', 'p.planet_id', '=', 'u.home_planet_id')
            ->select('u.id', 'u.user_is_bot', 'u.ally_id', 'u.ally_request', 'p.planet_galaxy', 'p.planet_system');

        $query->where(fn ($users) => $filter($users));

        return array_values(array_map(static fn (object $row): array => get_object_vars($row), $query->get()->all()));
    }

    /**
     * Systems between two homes in the same galaxy.
     *
     * @param array<string, mixed> $one
     * @param array<string, mixed> $other
     */
    private function distance(array $one, array $other): int
    {
        return abs(self::asInt($one['planet_system'] ?? 0) - self::asInt($other['planet_system'] ?? 0));
    }
}
