<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Game;

use App\Http\Controllers\Game\AllianceController;
use App\Http\Controllers\Game\ChatController;
use App\Http\Controllers\Game\EmpireController;
use App\Http\Controllers\Game\MessagesController;
use App\Http\Controllers\Game\NoticesController;
use App\Http\Controllers\Game\SearchController;
use App\Libraries\Users;
use App\Models\User;
use App\Services\RegistrationService;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Tests\MysqlTestCase;

/**
 * The search, the empire view, notes, messages and the alliance circular,
 * as a player uses them.
 */
#[CoversClass(SearchController::class)]
#[CoversClass(EmpireController::class)]
#[CoversClass(NoticesController::class)]
#[CoversClass(ChatController::class)]
#[CoversClass(MessagesController::class)]
#[CoversClass(AllianceController::class)]
class PlayerPagesMysqlTest extends MysqlTestCase
{
    private User $player;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret', 'version.files' => '4.0.0']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        DB::table('options')->whereIn('name', ['last_cleanup', 'last_backup', 'stat_last_update'])->update(['value' => (string) time()]);

        $this->player = $this->register('Player');
        $this->other = $this->register('Other_One');
    }

    /**
     * Regression: % and _ were wildcards ("_" found every player), and the
     * place linked to a page that does not exist.
     */
    public function testTheSearchTakesPercentAndUnderscoreAsWritten(): void
    {
        $this->register('Third');
        DB::table('users_statistics')->update(['user_statistic_total_rank' => 1]);

        $this->playing()->post('/game.php?page=search', ['searchType' => 'playerName', 'searchText' => '_'])->assertOk()
            ->assertSee('Other_One')->assertDontSee('Third')
            ->assertSee('page=highscore', false)->assertDontSee('page=statistics', false);
        $this->playing()->post('/game.php?page=search', ['searchType' => 'playerName', 'searchText' => '%'])->assertOk()->assertDontSee('Other_One');
    }

    /**
     * Regression: a moon showed the basic income of a planet.
     */
    public function testAMoonHasNoBasicIncomeInTheEmpire(): void
    {
        $home = DB::table('planets')->where('planet_id', $this->player->home_planet_id)->first();
        $this->assertNotNull($home);
        $moon = DB::table('planets')->insertGetId([
            'planet_user_id' => $this->player->id, 'planet_name' => 'Moon', 'planet_type' => 3,
            'planet_galaxy' => $home->planet_galaxy, 'planet_system' => $home->planet_system, 'planet_planet' => $home->planet_planet,
        ], 'planet_id');
        DB::table('buildings')->insert(['building_planet_id' => $moon]);
        DB::table('defenses')->insert(['defense_planet_id' => $moon]);
        DB::table('ships')->insert(['ship_planet_id' => $moon]);

        $rows = $this->playing()->get('/game.php?page=empire')->assertOk()->assertSee('page=resourcesettings', false)->viewData('metalRow');

        $this->assertIsArray($rows);
        $production = array_column($rows, 'planetProduction', 'planetId');
        $this->assertSame('0', $production[$moon]);
        $this->assertNotSame('0', $production[$this->player->home_planet_id]);
    }

    /**
     * Regression: a title above 32 characters failed in the database, and
     * everything after a "<" was lost.
     */
    public function testANoteKeepsItsTextAndATitleOfAnyLengthIsCut(): void
    {
        $this->playing()->post('/game.php?page=notices', ['s' => 1, 'u' => 1, 'title' => str_repeat('ä', 60), 'text' => 'if metal < 5000: <wait>'])->assertRedirect();

        $note = DB::table('notes')->sole();
        $this->assertSame(str_repeat('ä', 30), $note->note_title);
        $this->assertSame('if metal < 5000: <wait>', $note->note_text);
    }

    /**
     * Regression: a text above 64 KB failed in the database, and one player
     * could fill another's inbox without end.
     */
    public function testMessagesAreCutAndLimitedPerMinute(): void
    {
        $url = '/game.php?page=chat&playerId=' . $this->other->id;

        $this->playing()->post($url, ['subject' => str_repeat('s', 90), 'text' => str_repeat('ä', 70000)])->assertOk();
        $message = DB::table('messages')->where('message_receiver', $this->other->id)->where('message_sender', $this->player->id)->sole();
        $this->assertSame(str_repeat('s', 40), $message->message_subject);
        $this->assertSame(5000, mb_strlen((string) $message->message_text));

        for ($i = 0; $i < 12; $i++) {
            $response = $this->playing()->post($url, ['subject' => 'Hi', 'text' => 'there']);
        }

        $response->assertOk()->assertSee(__('game/chat.pm_too_many'))->assertSee('there');
        $this->assertSame(10, DB::table('messages')->where('message_sender', $this->player->id)->count());
    }

    /**
     * Regression: the name was shown with the coordinates of any planet of
     * the receiver.
     */
    public function testAMessageIsAddressedToTheHomePlanet(): void
    {
        DB::table('planets')->insert(['planet_id' => 9000, 'planet_user_id' => $this->other->id, 'planet_name' => 'Colony', 'planet_galaxy' => 7, 'planet_system' => 77, 'planet_planet' => 7]);
        DB::table('users')->where('id', $this->other->id)->update(['home_planet_id' => 9000]);

        $this->playing()->get('/game.php?page=chat&playerId=' . $this->other->id)->assertOk()->assertSee('7:77:7');
    }

    /**
     * Regression: the address book showed players the operators' sign-in
     * e-mail addresses, and "delete all shown" deleted only the first type.
     */
    public function testTheMessagesPageHidesAddressesAndDeletesAllShownTypes(): void
    {
        DB::table('users')->where('id', $this->other->id)->update(['authlevel' => 3]);
        $this->playing()->get('/game.php?page=messages')->assertOk()
            ->assertDontSee('other_one@example.com')->assertDontSee('mailto:', false)
            ->assertSee('page=chat&playerId=' . $this->other->id, false);

        DB::table('messages')->delete();
        DB::table('premium')->where('premium_user_id', $this->player->id)->update(['premium_officier_commander' => time() + 1000]);

        foreach ([0, 1, 4] as $type) {
            DB::table('messages')->insert(['message_receiver' => $this->player->id, 'message_sender' => 0, 'message_time' => time(), 'message_type' => $type, 'message_from' => 'x', 'message_subject' => 'x', 'message_text' => 'x', 'message_read' => 0]);
        }

        $this->playing()->post('/game.php?page=messages&dsp=1&espioopen=on&combatopen=on', ['deletemessages' => 'deleteallshown'])->assertRedirect();
        $this->assertSame([4], DB::table('messages')->pluck('message_type')->all());
    }

    /**
     * Regression: a circular to one rank went to the members of the next.
     */
    public function testACircularToARankReachesThatRank(): void
    {
        $third = $this->register('Third');
        $rights = '"rights":{"1":1,"2":1,"3":1,"4":1,"5":1,"6":1,"7":1,"8":1,"9":1}';
        $alliance = DB::table('alliance')->insertGetId([
            'alliance_name' => 'Testers', 'alliance_tag' => 'TST', 'alliance_owner' => $this->player->id, 'alliance_register_time' => time(),
            'alliance_ranks' => '[{"rank":"Leader",' . $rights . '},{"rank":"Newcomer",' . $rights . '},{"rank":"Officer",' . $rights . '}]',
        ]);
        DB::table('alliance_statistics')->insert(['alliance_statistic_alliance_id' => $alliance]);

        foreach ([[$this->player, 0], [$this->other, 1], [$third, 2]] as [$user, $rank]) {
            DB::table('users')->where('id', $user->id)->update(['ally_id' => $alliance, 'ally_rank_id' => $rank]);
        }

        DB::table('messages')->delete();
        $page = $this->playing()->get('/game.php?page=alliance&mode=circular')->assertOk()->getContent();
        preg_match('/<option value="(\d+)"[^>]*>\s*Officer/', (string) $page, $option);

        $this->playing()->post('/game.php?page=alliance&mode=circular&sendmail=1', ['r' => $option[1] ?? 'no such rank', 'text' => 'Officers only'])->assertOk();

        $this->assertSame([$third->id], DB::table('messages')->pluck('message_receiver')->all());
    }

    /**
     * Regression: who may manage the alliance gave their own rank every
     * right, the founder's included, and whoever manages applications put
     * themselves into a higher rank.
     */
    public function testNobodyGivesThemselvesRightsTheyDoNotHold(): void
    {
        $rights = static fn (int ...$on): string => '"rights":{' . implode(',', array_map(static fn (int $right): string => '"' . $right . '":' . (in_array($right, $on, true) ? 1 : 0), range(1, 9))) . '}';
        $alliance = DB::table('alliance')->insertGetId([
            'alliance_name' => 'Testers', 'alliance_tag' => 'TST', 'alliance_owner' => $this->other->id, 'alliance_register_time' => time(),
            'alliance_ranks' => '[{"rank":"Leader",' . $rights(...range(1, 9)) . '},{"rank":"Newcomer",' . $rights() . '},{"rank":"Manager",' . $rights(6) . '},{"rank":"Deputy",' . $rights(1, 2, 6, 9) . '}]',
        ]);
        DB::table('alliance_statistics')->insert(['alliance_statistic_alliance_id' => $alliance]);
        DB::table('users')->where('id', $this->other->id)->update(['ally_id' => $alliance, 'ally_rank_id' => 0]);
        DB::table('users')->where('id', $this->player->id)->update(['ally_id' => $alliance, 'ally_rank_id' => 2]);

        $all = array_fill_keys(array_map(static fn (int $right): string => 'u2r' . $right, range(1, 9)), 'on');
        $this->playing()->post('/game.php?page=alliance&mode=admin&edit=rights', $all + ['id' => [2]]);
        $this->playing()->post('/game.php?page=alliance&mode=admin&edit=members&id=' . $this->player->id, ['newrang' => 3]);

        // the manager's rank: right 6 and nothing else
        $this->assertStringContainsString('"rank":"Manager",' . $rights(6), str_replace(' ', '', self::text(DB::table('alliance')->where('alliance_id', $alliance)->value('alliance_ranks'))));
        $this->assertSame('2', self::text(DB::table('users')->where('id', $this->player->id)->value('ally_rank_id')));
    }

    /**
     * Regression: a field sent as a list (?mode[]=1) ended in an error, and
     * filled the error log.
     */
    public function testAListWhereOneValueBelongsIsNoError(): void
    {
        foreach (['alliance&mode[]=1', 'buddies&mode[]=2', 'items&item[]=1', 'technologydetails&technology[]=1', 'galaxy&mode[]=1'] as $page) {
            $this->assertLessThan(500, $this->playing()->get('/game.php?page=' . $page)->getStatusCode(), $page);
        }
    }

    /**
     * Regression: every save of the preferences started the seven days
     * until the deletion again.
     */
    public function testSavingAgainKeepsTheDayOfTheDeletion(): void
    {
        $since = time() - 86400;
        DB::table('preferences')->where('preference_user_id', $this->player->id)->update(['preference_delete_mode' => $since]);

        $this->playing()->post('/game.php?page=preferences', ['preference_delete_mode' => 'on', 'preference_spy_probes' => 3])->assertOk();

        $this->assertSame((string) $since, self::text(DB::table('preferences')->where('preference_user_id', $this->player->id)->value('preference_delete_mode')));
    }

    /**
     * Regression: who took back their own request told the other it was
     * refused.
     */
    public function testTakingARequestBackRefusesNobody(): void
    {
        $request = DB::table('buddys')->insertGetId(['buddy_sender' => $this->player->id, 'buddy_receiver' => $this->other->id, 'buddy_status' => 0, 'buddy_request_text' => '']);
        DB::table('messages')->delete();

        $this->playing()->post('/game.php?page=buddies&mode=1&sm=1&bid=' . $request)->assertRedirect();

        $this->assertSame([0, 0], [DB::table('buddys')->count(), DB::table('messages')->count()]);
    }

    /**
     * Regression: inviting a player twice, or a name another group has,
     * ended in a database error.
     */
    public function testInvitingTwiceAndATakenNameAreNoErrors(): void
    {
        $home = (array) DB::table('planets')->where('planet_user_id', $this->player->id)->first();
        $acs = static fn (string $name, int $owner): int => (int) DB::table('acs')->insertGetId(['acs_name' => $name, 'acs_owner' => $owner, 'acs_galaxy' => 1, 'acs_system' => 2, 'acs_planet' => 3, 'acs_planet_type' => 1]);
        $acs('AG-taken', $this->other->id);
        $group = $acs('AG-mine', $this->player->id);
        DB::table('acs_members')->insert(['acs_group_id' => $group, 'acs_user_id' => $this->player->id]);
        $fleet = DB::table('fleets')->insertGetId([
            'fleet_owner' => $this->player->id, 'fleet_mission' => 1, 'fleet_amount' => 1, 'fleet_array' => '204,1;', 'fleet_group' => $group, 'fleet_mess' => 0, 'fleet_creation' => time(),
            'fleet_start_time' => time() + 600, 'fleet_start_galaxy' => $home['planet_galaxy'], 'fleet_start_system' => $home['planet_system'], 'fleet_start_planet' => $home['planet_planet'], 'fleet_start_type' => 1,
            'fleet_end_time' => time() + 1200, 'fleet_end_stay' => 0, 'fleet_end_galaxy' => 1, 'fleet_end_system' => 2, 'fleet_end_planet' => 3, 'fleet_end_type' => 1, 'fleet_target_owner' => $this->other->id,
        ]);
        $url = '/game.php?page=federationlayer&fleet=' . $fleet;

        foreach ([['search' => '1', 'addtogroup' => $this->other->name], ['search' => '1', 'addtogroup' => $this->other->name], ['add' => '1', 'friends_list' => $this->other->id], ['save' => '1', 'name_acs' => 'AG-taken']] as $form) {
            $this->assertLessThan(500, $this->playing()->post($url, $form)->getStatusCode(), (string) json_encode($form));
        }

        $this->assertSame('AG-mine', DB::table('acs')->where('acs_id', $group)->value('acs_name'));
        $this->assertSame(1, DB::table('acs_members')->where('acs_group_id', $group)->where('acs_user_id', $this->other->id)->count());
    }

    /**
     * Regression: the page asked the database once for every buddy.
     */
    public function testTheBuddyListTakesTheSameQueriesForAnyLength(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->playing()->get('/game.php?page=buddies')->assertOk()->assertSee('Other');
            DB::disableQueryLog();

            // the page also brings the planet up to date, which takes a query
            // more when a second has passed: only those for the list count
            return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/buddys|alliance/', $query['query']) === 1));
        };
        DB::table('buddys')->insert(['buddy_sender' => $this->player->id, 'buddy_receiver' => $this->other->id, 'buddy_status' => 1, 'buddy_request_text' => '']);
        $queries();
        $one = $queries();

        foreach (range(1, 5) as $n) {
            DB::table('buddys')->insert(['buddy_sender' => $this->register('Friend' . $n)->id, 'buddy_receiver' => $this->player->id, 'buddy_status' => $n % 2, 'buddy_request_text' => 'hi']);
        }

        $this->assertGreaterThan(0, $one);
        $this->assertSame($one, $queries());
        $this->playing()->get('/game.php?page=buddies')->assertSee('Friend1')->assertSee('Friend2');
    }

    /**
     * Regression: astrophysics divided the time of every research by one
     * more than its level.
     */
    public function testAstrophysicsDoesNotShortenTheResearch(): void
    {
        DB::table('buildings')->where('building_planet_id', $this->player->home_planet_id)->update(['building_laboratory' => 5]);
        $times = [];

        foreach ([0, 9] as $level) {
            DB::table('research')->where('research_user_id', $this->player->id)->update(['research_astrophysics' => $level]);
            $page = (string) $this->playing()->get('/game.php?page=research')->assertOk()->getContent();
            $this->assertSame(1, preg_match('#' . preg_quote((string) __('game/technologies.research_energy_technology'), '#') . '.*?' . preg_quote((string) __('game/research.re_time'), '#') . '([^<]+)#s', $page, $match));
            $times[] = trim($match[1] ?? '');
        }

        $this->assertNotSame('', $times[0]);
        $this->assertSame($times[0], $times[1]);
    }

    private function playing(): static
    {
        (new ReflectionProperty(Users::class, 'instance'))->setValue(null, null);

        $password = User::findOrFail($this->player->id)->getAuthPassword();

        return $this->actingAs($this->player)->withSession(['user_id' => $this->player->id, 'user_password' => Hash::make($password . '-test-secret')]);
    }

    private function register(string $name): User
    {
        $user = app(RegistrationService::class)->register(['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $user);

        return $user->refresh();
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
