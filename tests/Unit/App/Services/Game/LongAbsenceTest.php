<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Game;

use App\Services\Game\LongAbsence;
use App\Services\SettingsService;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;

/**
 * Who the cleanup deletes for staying away: nobody who could not sign in.
 */
#[CoversClass(LongAbsence::class)]
class LongAbsenceTest extends DatabaseTestCase
{
    private const DAY = 86400;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(OptionsTableSeeder::class);
        $this->now = time();

        foreach ([1 => 40, 2 => 40, 3 => 40, 4 => 5] as $id => $daysAway) {
            DB::table('users')->insert(['id' => $id, 'name' => 'Player' . $id, 'email' => $id . '@example.com', 'password' => 'x', 'home_planet_id' => $id, 'current_planet' => $id, 'authlevel' => 0, 'onlinetime' => $this->now - $daysAway * self::DAY]);
            DB::table('preferences')->insert(['preference_user_id' => $id]);
        }
    }

    /**
     * Regression: a ban longer than a month ended with the account deleted.
     */
    public function testABannedPlayerHasAMonthAfterTheBan(): void
    {
        $this->ban(1, $this->now + self::DAY);
        $this->ban(2, $this->now - 5 * self::DAY);

        $this->assertSame([3], $this->absence()->toDelete($this->now));

        // long over
        DB::table('bans')->update(['until' => date('Y-m-d H:i:s', $this->now - 35 * self::DAY)]);
        $this->assertSame([1, 2, 3], $this->absence()->toDelete($this->now));
    }

    /**
     * Regression: a universe opened again after a month, or a server that
     * was down that long, lost nearly all its players with the first page.
     */
    public function testAStandstillCountsForNobody(): void
    {
        DB::table('users')->where('id', 1)->update(['onlinetime' => $this->now - 75 * self::DAY]);

        $this->absence()->forgiveStandstill($this->now - 38 * self::DAY, $this->now);

        // away for more than a month before it stood still
        $this->assertSame([1], $this->absence()->toDelete($this->now));
        $this->assertSame($this->now, DB::table('users')->where('id', 4)->value('onlinetime'));
    }

    public function testTheUsualSixHoursAreNoStandstill(): void
    {
        $this->absence()->forgiveStandstill($this->now - 7 * 3600, $this->now);
        $this->assertSame([1, 2, 3], $this->absence()->toDelete($this->now));

        // but nobody signs in while the game is switched off
        app(SettingsService::class)->write('game_enable', 0);
        $this->absence()->forgiveStandstill($this->now - 7 * 3600, $this->now);
        $this->assertSame($this->now - 40 * self::DAY + 7 * 3600, DB::table('users')->where('id', 1)->value('onlinetime'));
    }

    private function absence(): LongAbsence
    {
        return app(LongAbsence::class);
    }

    private function ban(int $user, int $until): void
    {
        DB::table('bans')->insert(['user_id' => $user, 'admin_id' => 4, 'details' => '', 'until' => date('Y-m-d H:i:s', $until)]);
    }
}
