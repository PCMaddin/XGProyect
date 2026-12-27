<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Account;

use App\Services\Account\EmailChange;
use App\Mail\NewEmail;
use App\Mail\EmailChanged;
use App\Http\Controllers\Account\VerifyEmailController;
use App\Libraries\Users;
use App\Mail\VerifyEmail;
use App\Mail\Welcome;
use App\Models\User;
use App\Services\Account\EmailVerification;
use App\Services\RegistrationService;
use App\Services\SettingsService;
use App\View\Components\Game\VerifyEmail as VerifyEmailBanner;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Tests\MysqlTestCase;

/**
 * A player who registered on the start page confirms the email address
 * with the link from the mail; until then every game page reminds them, the
 * shop sells nothing, and after a week the account is deleted. A link for
 * another address or a forged one confirms nothing. Players the admin
 * created, bots and admins need no link, and without the option everyone
 * counts as confirmed.
 */
#[CoversClass(EmailVerification::class)]
#[CoversClass(EmailChange::class)]
#[CoversClass(VerifyEmailController::class)]
#[CoversClass(VerifyEmailBanner::class)]
class EmailVerificationMysqlTest extends MysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret', 'version.files' => '4.0.0']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        DB::table('options')->whereIn('name', ['last_cleanup', 'last_backup', 'stat_last_update'])->update(['value' => (string) time()]);
        Mail::fake();
    }

    public function testANewPlayerConfirmsTheAddressWithTheLinkFromTheMail(): void
    {
        $this->post('/register', ['username' => 'Newbie', 'email' => 'newbie@example.com', 'password' => 'secret-password', 'agb' => 'on'])
            ->assertRedirect('game.php?page=overview');

        $user = User::where('email', 'newbie@example.com')->sole();
        $this->assertNull($user->email_verified_at);
        Mail::assertNotSent(Welcome::class);
        $link = '';
        Mail::assertSent(VerifyEmail::class, function (VerifyEmail $mail) use (&$link): bool {
            $link = $mail->link;

            return $mail->hasTo('newbie@example.com');
        });

        $this->asPlayer($user)->get('/game.php?page=overview')->assertOk()->assertSee('id="verify-email"', false)->assertSee('newbie@example.com')
            // every game page leads to "report a problem", from this page
            ->assertSee('/account/report?from=%2Fgame.php%3Fpage%3Doverview', false);

        // the link works without signing in, on any device
        $this->app['auth']->forgetGuards();
        $this->get($link)->assertOk()->assertSee(__('account/verify.vf_done_title'));
        $this->assertNotNull($user->refresh()->email_verified_at);

        $this->asPlayer($user)->get('/game.php?page=overview')->assertOk()->assertDontSee('id="verify-email"', false);
    }

    public function testAForgedLinkOrOneForAnotherAddressConfirmsNothing(): void
    {
        $user = $this->unconfirmed('Newbie', 'newbie@example.com');
        $link = app(EmailVerification::class)->link($user);

        $this->get(str_replace('/verify/' . $user->id . '/', '/verify/' . ($user->id + 1) . '/', $link))->assertForbidden();
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=' . str_repeat('0', 64), $link) ?? '')->assertForbidden();

        // the address changed after the mail went out
        DB::table('users')->where('id', $user->id)->update(['email' => 'other@example.com']);
        $this->get($link)->assertForbidden();

        $this->assertNull($user->refresh()->email_verified_at);
    }

    /**
     * Regression: without a confirmed address no limit applied: each change
     * mailed another stranger.
     */
    public function testTheAddressIsNotChangedInALoop(): void
    {
        $user = $this->unconfirmed('Newbie', 'newbie@example.com');
        $changed = 0;

        for ($i = 0; $i < 12; $i++) {
            app(EmailChange::class)->allowed($user) && $changed++;
        }

        $this->assertLessThan(12, $changed);
        $this->assertGreaterThan(0, $changed);
        $this->asPlayer($user)->post('/game.php?page=preferences', ['new_user_email' => 'stranger@example.com', 'confirmation_user_password' => 'secret-password']);
        $this->assertSame('newbie@example.com', $user->refresh()->email);
    }

    public function testTheShopSellsNothingBeforeTheConfirmation(): void
    {
        config(['premium.stripe.secret' => 'sk_test_key', 'premium.stripe.webhook_secret' => 'whsec_test']);
        app(SettingsService::class)->write('premium_mode', 'pay2win');
        Http::fake();
        $user = $this->unconfirmed('Buyer', 'buyer@example.com');

        $this->asPlayer($user)->post('/game.php?page=darkmatter', ['package' => 'dm_10k', 'withdrawal_waiver' => '1'])
            ->assertOk()->assertSee(__('game/darkmatter.dm_verify_email_first'));

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('dark_matter_orders')->count());
    }

    public function testThePlayerAsksForTheLinkAgain(): void
    {
        $user = $this->unconfirmed('Newbie', 'newbie@example.com');

        $this->asPlayer($user)->from('/game.php?page=overview')->post('/account/verify/resend')
            ->assertRedirect('/game.php?page=overview')->assertSessionHas('verify_email_status', __('account/verify.vf_resent'));

        Mail::assertSent(VerifyEmail::class, 1);
    }

    public function testUnconfirmedAccountsGoAfterAWeekAndNobodyElse(): void
    {
        $old = time() - 8 * 86400;
        $gone = $this->unconfirmed('Gone', 'gone@example.com', $old);
        $fresh = $this->unconfirmed('Fresh', 'fresh@example.com');
        $confirmed = $this->unconfirmed('Confirmed', 'confirmed@example.com', $old);
        app(EmailVerification::class)->confirm($confirmed);
        $admin = $this->unconfirmed('Admin', 'admin@example.com', $old);
        DB::table('users')->where('id', $admin->id)->update(['authlevel' => 3]);
        $bot = $this->unconfirmed('Bot', 'bot@example.com', $old);
        DB::table('users')->where('id', $bot->id)->update(['user_is_bot' => 1]);

        $this->assertSame(1, app(EmailVerification::class)->pruneUnconfirmed(time()));

        $this->assertNull(DB::table('users')->find($gone->id));
        $this->assertSame(0, DB::table('planets')->where('planet_user_id', $gone->id)->count());
        foreach ([$fresh, $confirmed, $admin, $bot] as $kept) {
            $this->assertNotNull(DB::table('users')->find($kept->id), $kept->name);
        }
    }

    public function testWithoutTheOptionEveryoneCountsAsConfirmed(): void
    {
        app(SettingsService::class)->write('reg_verify_email', 0);

        $this->post('/register', ['username' => 'Newbie', 'email' => 'newbie@example.com', 'password' => 'secret-password', 'agb' => 'on']);

        $user = User::where('email', 'newbie@example.com')->sole();
        $this->assertNotNull($user->email_verified_at);
        Mail::assertNotSent(VerifyEmail::class);
        Mail::assertSent(Welcome::class);

        // switched on later, nobody who registered meanwhile is deleted
        app(SettingsService::class)->write('reg_verify_email', 1);
        DB::table('users')->update(['register_time' => time() - 30 * 86400]);
        $this->assertSame(0, app(EmailVerification::class)->pruneUnconfirmed(time()));
    }

    public function testAFinishedPasswordResetConfirmsTheAddress(): void
    {
        $user = $this->unconfirmed('Newbie', 'newbie@example.com');
        $broker = Password::broker();
        $this->assertInstanceOf(\Illuminate\Auth\Passwords\PasswordBroker::class, $broker);
        $token = $broker->createToken($user);

        $this->post('/account/reset', ['token' => $token, 'email' => 'newbie@example.com', 'password' => 'new-secret-password', 'password_confirmation' => 'new-secret-password'])
            ->assertRedirect(route('account.recover'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function testTheMailHoldsTheSignedLinkForThisUniverse(): void
    {
        $user = $this->unconfirmed('Newbie', 'newbie@example.com');
        $link = app(EmailVerification::class)->link($user);

        $this->assertStringContainsString('/account/verify/' . $user->id . '/' . EmailVerification::hash('newbie@example.com'), $link);
        $this->assertTrue(URL::hasValidSignature(\Illuminate\Http\Request::create($link), false));

        // on APP_URL, whatever host the request named (a forged Host header
        // would send the player to someone else's server)
        config(['app.url' => 'https://game.example.org']);
        $this->assertStringStartsWith('https://game.example.org/account/verify/', app(EmailVerification::class)->link($user));
        $this->get(app(EmailVerification::class)->link($user))->assertOk();
        $this->assertNotNull($user->refresh()->email_verified_at);

        $html = (new VerifyEmail('Newbie', $link, time() + 7 * 86400))->locale('de')->render();
        $this->assertStringContainsString(htmlspecialchars($link, ENT_QUOTES), $html);
        $this->assertStringContainsString(__('account/verify.vf_mail_button', [], 'de'), $html);
    }

    private function unconfirmed(string $name, string $email, ?int $registered = null): User
    {
        $user = app(RegistrationService::class)->register(['name' => $name, 'email' => $email, 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $user);

        if ($registered !== null) {
            DB::table('users')->where('id', $user->id)->update(['register_time' => $registered]);
        }

        // as the registration returns it, without what the database fills in
        return $user;
    }

    private function asPlayer(User $user): static
    {
        (new ReflectionProperty(Users::class, 'instance'))->setValue(null, null);
        $password = User::findOrFail($user->id)->getAuthPassword();

        return $this->actingAs($user)->withSession([
            'user_id' => $user->id,
            'user_password' => Hash::make($password . '-test-secret'),
        ]);
    }

    /**
     * Regression: a confirmed player entered any address and stayed
     * "confirmed" with it.
     */
    public function testANewAddressCountsOnceItsLinkIsOpened(): void
    {
        $player = $this->confirmed('Veteran');
        $change = fn (string $email) => $this->asPlayer($player->refresh())->post('/game.php?page=preferences', ['new_user_email' => $email, 'confirmation_email_password' => 'secret-password']);

        $change('new@example.com')->assertOk()->assertSee('We sent a link to new@example.com');
        $this->assertSame('veteran@example.com', $player->refresh()->email);
        $link = '';
        Mail::assertSent(NewEmail::class, function (NewEmail $mail) use (&$link): bool {
            $link = $mail->link;

            return $mail->hasTo('new@example.com');
        });
        // no address in the logs of a web server
        $this->assertStringNotContainsString('new%40', $link);
        $this->assertStringNotContainsString('new@', $link);

        // a link changed on the way, or one past its day, does nothing
        $this->get($link . 'x')->assertForbidden();
        $this->travel(25)->hours();
        $this->get($link)->assertForbidden();
        $this->travelBack();
        $this->assertSame('veteran@example.com', $player->refresh()->email);

        $this->get($link)->assertOk();
        $this->assertSame('new@example.com', $player->refresh()->email);
        $this->assertNotNull($player->email_verified_at);
        Mail::assertSent(EmailChanged::class, static fn (EmailChanged $mail): bool => $mail->hasTo('veteran@example.com'));
        // the mail program opened it first: the player's own click is fine too
        $this->get($link)->assertOk();
    }

    public function testAnOldLinkOrATakenAddressChangesNothing(): void
    {
        $player = $this->confirmed('Veteran');
        $change = app(EmailChange::class);
        $link = $change->link($player, 'first@example.com', time() + 60);
        $taken = $change->link($player, 'other@example.com', time() + 60);
        $this->confirmed('Other');

        $this->get($taken)->assertForbidden();
        $player->email = 'meanwhile@example.com';
        $player->save();
        $this->get($link)->assertForbidden();
        $this->assertSame('meanwhile@example.com', $player->refresh()->email);
        $this->assertFalse($change->confirm('garbage'));
    }

    public function testLinksToOtherAddressesAreFewAndWithoutTheOptionNoneIsNeeded(): void
    {
        $player = $this->confirmed('Veteran');
        $change = app(EmailChange::class);
        $this->assertSame([true, true, true, false], array_map(static fn (int $n): bool => $change->request($player, 'n' . $n . '@example.com', time()), [1, 2, 3, 4]));

        $this->assertTrue($change->needsConfirmation($player));
        app(SettingsService::class)->write(EmailVerification::OPTION, '0');
        $this->assertFalse(app(EmailChange::class)->needsConfirmation($player));
        // never confirmed: a typing mistake is put right at once
        $player->email_verified_at = null;
        app(SettingsService::class)->write(EmailVerification::OPTION, '1');
        $this->assertFalse(app(EmailChange::class)->needsConfirmation($player));
        app(EmailChange::class)->changedAtOnce($player, 'typo@example.com');
        Mail::assertSent(VerifyEmail::class, static fn (VerifyEmail $mail): bool => $mail->hasTo('veteran@example.com'));
    }

    /**
     * Regression: who got into an account asked for a link, and the
     * player's new password did not stop it; the player heard of it only
     * when the address was gone.
     */
    public function testANewPasswordTakesTheLinkBackAndTheOldAddressIsTold(): void
    {
        $player = $this->confirmed('Veteran');
        $this->assertTrue(app(EmailChange::class)->request($player, 'thief@example.com', time()));
        $link = '';
        Mail::assertSent(NewEmail::class, function (NewEmail $mail) use (&$link): bool {
            $link = $mail->link;

            return true;
        });
        Mail::assertSent(EmailChanged::class, static fn (EmailChanged $mail): bool => $mail->requested && $mail->hasTo('veteran@example.com') && str_contains($mail->render(), 'change your password'));

        $player->password = 'a-new-password';
        $player->save();

        $this->get($link)->assertForbidden();
        $this->assertSame('veteran@example.com', $player->refresh()->email);
    }

    private function confirmed(string $name): User
    {
        $player = app(RegistrationService::class)->register(['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $player);
        app(EmailVerification::class)->confirm($player);

        return $player->refresh();
    }
}
