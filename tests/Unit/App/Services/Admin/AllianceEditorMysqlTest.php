<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Admin;

use App\Libraries\Alliance\Ranks;
use App\Models\Alliance;
use App\Models\User;
use App\Services\Admin\AllianceEditor;
use App\Services\Game\AllianceService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\MysqlTestCase;

/**
 * Alliances in the admin panel follow the rules of the alliance page: the
 * founder is a member and stays, and nobody else is touched.
 */
#[CoversClass(AllianceEditor::class)]
#[CoversClass(AllianceService::class)]
class AllianceEditorMysqlTest extends MysqlTestCase
{
    private AllianceEditor $editor;

    /** @var list<int> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->editor = app(AllianceEditor::class);

        foreach (['One', 'Two', 'Three', 'Four'] as $i => $name) {
            $this->users[] = User::create(['name' => $name, 'email' => $name . '@example.com', 'password' => 'secret-password', 'home_planet_id' => $i + 1, 'current_planet' => $i + 1])->id;
        }
    }

    public function testAnAllianceIsFoundedUnderTheRulesOfTheGame(): void
    {
        [$one, $two] = $this->users;
        // an earlier application
        DB::table('users')->where('id', $one)->update(['ally_request' => 9, 'ally_request_text' => 'please', 'ally_rank_id' => 1]);

        $this->assertFalse($this->editor->createAlliance('Te', 'TST', $one));
        $this->assertFalse($this->editor->createAlliance('Testers', 'TOOLONGTAG', $one));
        $this->assertFalse($this->editor->createAlliance('<b>Test', 'TST', $one));
        $this->assertFalse($this->editor->createAlliance('Testers', 'TST', 999));
        $this->assertTrue($this->editor->createAlliance('Testers', 'TST', $one));
        $this->assertFalse($this->editor->createAlliance('Others', 'OTH', $one));
        $this->assertFalse($this->editor->createAlliance('Testers', 'OTH', $two));
        $this->assertFalse($this->editor->createAlliance('Others', 'TST', $two));

        $this->assertSame([1, 0, Ranks::FOUNDER], $this->membership($one));
        $this->assertSame(1, DB::table('alliance_statistics')->count());
    }

    /**
     * Regression: a player outside the alliance could become its founder,
     * and the founder's rank stayed with the old one.
     */
    public function testANewFounderIsAMemberAndTakesTheRank(): void
    {
        [$one, $two, $three] = $this->users;
        $alliance = $this->alliance();
        DB::table('users')->where('id', $two)->update(['ally_id' => $alliance->alliance_id, 'ally_rank_id' => Ranks::NEWCOMER]);

        $this->assertFalse($this->editor->saveInfo($alliance, ['alliance_owner' => $three]));
        $this->assertEquals($one, $alliance->fresh()?->alliance_owner);

        $this->assertTrue($this->editor->saveInfo($alliance, ['alliance_owner' => $two, 'alliance_web' => 'https://example.com']));
        $this->assertEquals($two, $alliance->fresh()?->alliance_owner);
        $this->assertSame([$alliance->alliance_id, 0, Ranks::NEWCOMER], $this->membership($one));
        $this->assertSame([$alliance->alliance_id, 0, Ranks::FOUNDER], $this->membership($two));
    }

    /**
     * Regression: a posted id took any player out of their alliance, and the
     * founder could be removed.
     */
    public function testOnlyMembersOfTheAllianceAreChangedAndTheFounderStays(): void
    {
        [$one, $two, $three] = $this->users;
        $alliance = $this->alliance();
        DB::table('users')->where('id', $two)->update(['ally_id' => $alliance->alliance_id, 'ally_rank_id' => Ranks::NEWCOMER]);
        DB::table('users')->where('id', $three)->update(['ally_id' => 77, 'ally_rank_id' => Ranks::NEWCOMER]);

        $this->editor->saveMemberRanks($alliance, [$one => Ranks::NEWCOMER, $two => Ranks::FOUNDER, $three => Ranks::NEWCOMER]);
        $this->editor->saveMemberRanks($alliance, [$two => 42]);
        $this->assertSame([Ranks::FOUNDER, Ranks::NEWCOMER], [$this->membership($one)[2], $this->membership($two)[2]]);

        $this->assertFalse($this->editor->removeMembers($alliance, [$one, $two]));
        $this->assertTrue($this->editor->removeMembers($alliance, [$two, $three]));
        $this->assertSame([0, 0, 0], $this->membership($two));
        $this->assertSame(77, $this->membership($three)[0]);
        $this->assertSame($alliance->alliance_id, $this->membership($one)[0]);
    }

    /**
     * Regression: applicants waited for the answer of an alliance that no
     * longer existed and could not apply elsewhere.
     */
    public function testDissolvingFreesMembersAndApplicants(): void
    {
        [$one, $two, $three] = $this->users;
        $alliance = $this->alliance();
        DB::table('users')->where('id', $two)->update(['ally_request' => $alliance->alliance_id, 'ally_request_text' => 'please', 'ally_rank_id' => 1]);
        DB::table('users')->where('id', $three)->update(['ally_id' => 77, 'ally_rank_id' => 1]);

        app(AllianceService::class)->dissolve($alliance->alliance_id);

        $this->assertSame([[0, 0, 0], [0, 0, 0], [77, 0, 1]], array_map($this->membership(...), [$one, $two, $three]));
        $this->assertSame([0, 0], [DB::table('alliance')->count(), DB::table('alliance_statistics')->count()]);
    }

    private function alliance(): Alliance
    {
        $this->assertTrue($this->editor->createAlliance('Testers', 'TST', $this->users[0]));

        return Alliance::where('alliance_tag', 'TST')->firstOrFail();
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function membership(int $userId): array
    {
        $user = User::findOrFail($userId);

        return [(int) $user->ally_id, (int) $user->ally_request, (int) $user->ally_rank_id];
    }
}
