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
}
