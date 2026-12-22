<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Ban;
use App\Models\Planets;
use App\Services\Game\VacationModeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bans a player and lifts it again. Banning puts all mines at 0 %, which nobody undid: the
 * player came back to an empire that produced nothing. Planets with every
 * producer at 0 % run in full again, unless the player is on vacation
 * (ending it does the same).
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class Bans
{
    public function __construct(private VacationModeService $vacation)
    {
    }

    public function set(int $userId, int $adminId, string $details, int $hours, bool $vacationMode): void
    {
        $until = $this->until($userId, $hours);

        DB::transaction(function () use ($userId, $adminId, $details, $until, $vacationMode): void {
            $isNew = Ban::where('user_id', $userId)->doesntExist();
            Ban::updateOrCreate(
                ['user_id' => $userId],
                [
                    'admin_id' => $adminId,
                    'details' => $details,
                    'until' => $until->toDateTimeString(),
                ]
            );

            $this->setVacation($userId, $vacationMode, $isNew);

            DB::table('planets')
                ->where('planet_user_id', $userId)
                ->update($this->vacation->producerPercents(0));
        });
    }

    /**
     * A vacation the player started keeps its start; the form shows the
     * switch as it is only for a ban that exists, so a new ban without it
     * does not end the vacation either.
     */
    private function setVacation(int $userId, bool $vacation, bool $isNew): void
    {
        $preferences = DB::table('preferences')->where('preference_user_id', $userId);

        if ($vacation) {
            $preferences->where(fn ($none) => $none->whereNull('preference_vacation_mode')->orWhere('preference_vacation_mode', 0))
                ->update(['preference_vacation_mode' => time()]);

            return;
        }

        if (!$isNew) {
            $preferences->update(['preference_vacation_mode' => null]);
        }
    }

    /**
     * Added to what is left of a running ban; never before now.
     */
    private function until(int $userId, int $hours): Carbon
    {
        $running = Ban::where('user_id', $userId)->value('until');
        $from = is_string($running) || $running instanceof \DateTimeInterface ? Carbon::parse($running) : Carbon::now();

        return Carbon::now()->max(Carbon::now()->max($from)->addHours($hours));
    }

    public function lift(int $userId): void
    {
        DB::transaction(function () use ($userId): void {
            if (Ban::where('user_id', $userId)->delete() < 1) {
                return;
            }

            if (DB::table('preferences')->where('preference_user_id', $userId)->where('preference_vacation_mode', '>', 0)->exists()) {
                return;
            }

            $planets = Planets::where('planet_user_id', $userId);

            foreach (array_keys($this->vacation->producerPercents(0)) as $column) {
                $planets->where($column, 0);
            }

            $planets->update($this->vacation->producerPercents(10) + ['planet_last_update' => time()]);
        });
    }
}
