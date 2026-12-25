<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Admin;

use App\Core\Enumerators\UserRanksEnumerator as Ranks;
use App\Http\Controllers\Admin\BanController;
use App\Http\Controllers\Admin\Users\UsersController;
use App\Http\Middleware\AdminAuthorize;
use App\Http\Middleware\EndOldSessions;
use App\Http\Middleware\RequireTwoFactor;
use App\Models\User;
use App\Services\Admin\StaffRanks;
use App\Services\SessionService;
use App\Services\SettingsService;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;

/**
 * An operator of the game with the players' page keeps to those below:
 * no admin's password, no ban of a colleague, no rank above their own.
 * And a new password ends the sessions opened with the old one.
 */
#[CoversClass(StaffRanks::class)]
#[CoversClass(UsersController::class)]
#[CoversClass(BanController::class)]
#[CoversClass(AdminAuthorize::class)]
#[CoversClass(EndOldSessions::class)]
class StaffRanksTest extends DatabaseTestCase
{
    private const ALL_PAGES = '{"users":{"1":1,"2":1,"3":1},"ban":{"1":1,"2":1,"3":1}}';

    /** @var array<int, User> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        app(SettingsService::class)->write('admin_permissions', self::ALL_PAGES);
        $this->withoutMiddleware(RequireTwoFactor::class);

        foreach ([Ranks::PLAYER => 'player', Ranks::GO => 'operator', Ranks::SGO => 'senior', Ranks::ADMIN => 'admin'] as $rank => $name) {
            $user = new User(['name' => $name, 'email' => $name . '@example.com', 'password' => 'secret-password', 'home_planet_id' => $rank + 1, 'current_planet' => $rank + 1]);
            $user->authlevel = $rank;
            $user->save();
            DB::table('planets')->insert(['planet_id' => $rank + 1, 'planet_user_id' => $user->id, 'planet_name' => $name, 'planet_galaxy' => 1, 'planet_system' => 1, 'planet_planet' => $rank + 4]);
            DB::table('preferences')->insert(['preference_user_id' => $user->id]);
            $this->staff[$rank] = $user;
        }
    }

    public function testTheRules(): void
    {
        $may = fn (int $actor, int $target): bool => StaffRanks::mayChange($this->staff[$actor], $this->staff[$target]);

        $this->assertTrue($may(Ranks::ADMIN, Ranks::ADMIN));
        $this->assertTrue($may(Ranks::SGO, Ranks::GO));
        $this->assertTrue($may(Ranks::GO, Ranks::PLAYER));
        $this->assertFalse($may(Ranks::GO, Ranks::GO));
        $this->assertFalse($may(Ranks::SGO, Ranks::ADMIN));
        $this->assertFalse($may(Ranks::PLAYER, Ranks::PLAYER));
        $this->assertFalse(StaffRanks::mayGrant($this->staff[Ranks::GO], Ranks::ADMIN));
        $this->assertTrue(StaffRanks::mayGrant($this->staff[Ranks::GO], Ranks::PLAYER));
    }

    public function testAnOperatorTakesOverNoAdminAndMakesNone(): void
    {
        $this->as(Ranks::GO)->post(route('admin.users.info.update', $this->staff[Ranks::ADMIN]->id), $this->info(Ranks::ADMIN, ['password' => 'taken-over', 'password_confirmation' => 'taken-over']));
        $this->assertTrue(Hash::check('secret-password', $this->fresh(Ranks::ADMIN)->password));

        $this->as(Ranks::GO)->post(route('admin.users.info.update', $this->staff[Ranks::PLAYER]->id), $this->info(Ranks::PLAYER, ['authlevel' => Ranks::ADMIN]));
        $this->assertSame(Ranks::PLAYER, (int) $this->fresh(Ranks::PLAYER)->authlevel);

        $this->as(Ranks::GO)->post(route('admin.users.store'), ['name' => 'Mole', 'email' => 'mole@example.com', 'password' => 'secret-password', 'authlevel' => Ranks::ADMIN]);
        $this->assertSame(0, User::where('name', 'Mole')->where('authlevel', '>', Ranks::GO)->count());

        // what the page is for still works
        $this->as(Ranks::GO)->post(route('admin.users.info.update', $this->staff[Ranks::PLAYER]->id), $this->info(Ranks::PLAYER, ['username' => 'renamed']));
        $this->assertSame('renamed', $this->fresh(Ranks::PLAYER)->name);
    }

    public function testNobodyBansTheirOwnRankOrAbove(): void
    {
        foreach ([Ranks::GO, Ranks::ADMIN] as $target) {
            $this->as(Ranks::GO)->get(route('admin.ban.form', ['ban_name' => $this->staff[$target]->name]))->assertStatus(403);
        }
    }

    public function testAPlayerSeesNoAdminPageAtAll(): void
    {
        $this->as(Ranks::PLAYER)->get('/admin/home')->assertForbidden();
        $this->as(Ranks::PLAYER)->get('/admin/users')->assertForbidden();
    }

    public function testANewPasswordEndsAnOldSessionOnTheOtherPagesToo(): void
    {
        $old = app(SessionService::class);
        $player = $this->fresh(Ranks::PLAYER);
        $session = ['user_id' => $player->id, 'user_password' => $this->fingerprint($old, $player->password)];

        $this->actingAs($player)->withSession($session)->get('/account/security')->assertOk();

        $player->password = 'a-new-password';
        $player->save();
        $this->actingAs($player)->withSession($session)->get('/account/security');
        $this->assertGuest();
    }

    private function fingerprint(SessionService $sessions, string $password): string
    {
        $fingerprint = (new \ReflectionMethod(SessionService::class, 'fingerprint'))->invoke($sessions, $password);
        $this->assertIsString($fingerprint);

        return $fingerprint;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function info(int $rank, array $changes): array
    {
        $user = $this->fresh($rank);

        return $changes + ['username' => $user->name, 'email' => $user->email, 'authlevel' => $rank, 'home_planet_id' => $rank + 1, 'current_planet' => $rank + 1, 'ally_id' => 0];
    }

    private function as(int $rank): static
    {
        return $this->actingAs($this->fresh($rank));
    }

    private function fresh(int $rank): User
    {
        return User::findOrFail($this->staff[$rank]->id);
    }

    /**
     * Regression: only the account's own page asked for the rank; research,
     * dark matter, planets and moons of an admin were open to everyone with
     * the players' page, and one's own too.
     */
    public function testNobodyGivesDarkMatterAboveTheirRankOrToThemselves(): void
    {
        app(SettingsService::class)->write('admin_permissions', '{"userprogress":{"1":1,"2":1,"3":1},"userplanet":{"1":1,"2":1,"3":1}}');
        DB::table('premium')->insert(['premium_user_id' => $this->staff[Ranks::PLAYER]->id, 'premium_dark_matter' => 0]);

        foreach ([Ranks::ADMIN, Ranks::GO] as $target) {
            foreach (['admin.users.premium.update', 'admin.users.research.update', 'admin.users.planet.store'] as $page) {
                $this->as(Ranks::GO)->post(route($page, $this->staff[$target]->id), ['premium_dark_matter' => 1_000_000])->assertForbidden();
            }
        }

        // what the page is for still works
        $this->as(Ranks::GO)->post(route('admin.users.premium.update', $this->staff[Ranks::PLAYER]->id), ['premium_dark_matter' => 500])->assertRedirect();
    }

    /**
     * Regression: an ended session led to the sign-in's address, which is
     * POST only: an error page.
     */
    public function testAnEndedSessionLeadsToTheFormAndBack(): void
    {
        $this->get('/admin/users')->assertRedirect(route('admin.index', ['redirect' => 'users']));
        $this->get(route('admin.index', ['redirect' => 'users']))->assertOk();
    }

    /**
     * Regression: in the Docker stack the texts belong to the image; what
     * an admin saved had no effect and was gone after the next update.
     */
    public function testTheLanguageFilesOfTheImageAreNotEdited(): void
    {
        config(['app.language_editor' => false]);

        $this->as(Ranks::ADMIN)->post(route('admin.languages.update'), ['file' => 'en/game/chat.php', 'translations' => [['key' => 'pm_too_many', 'value' => 'x']]])->assertForbidden();
    }
}
