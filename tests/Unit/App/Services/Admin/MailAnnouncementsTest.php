<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Admin;

use App\Console\Commands\Game\SendAnnouncements;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Mail\Announcement;
use App\Models\MailAnnouncement;
use App\Models\User;
use App\Services\Admin\MailAnnouncements;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Regression: an announcement by mail went out within one page view, which
 * ended after ten minutes: with many players the rest got nothing, and
 * sending again wrote to the first ones twice.
 */
#[CoversClass(MailAnnouncements::class)]
#[CoversClass(SendAnnouncements::class)]
#[CoversClass(AnnouncementController::class)]
class MailAnnouncementsTest extends DatabaseTestCase
{
    private MailAnnouncements $announcements;

    /** @var list<string> who got a mail, in order */
    private array $got = [];

    /** @var list<string> the addresses the mail server refuses */
    private array $refused = [];

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        Cache::flush();
        $this->players(1, 12);
        DB::table('users')->where('id', 3)->update(['user_is_bot' => true]);
        $this->announcements = app(MailAnnouncements::class);
        config(['mail.default' => 'array']);
        // just before a mail goes out: the server may refuse it
        app('events')->listen(\Illuminate\Mail\Events\MessageSending::class, function (\Illuminate\Mail\Events\MessageSending $event): void {
            $address = $event->message->getTo()[0]->getAddress();

            if ($this->down || in_array($address, $this->refused, true)) {
                throw new RuntimeException('refused: ' . $address);
            }

            $this->got[] = $address;
        });
    }

    public function testEveryPlayerGetsItOnceOverSeveralRuns(): void
    {
        $id = $this->announcements->add('News', 'Hello %player%', time())->id;
        $this->assertSame(4, $this->announcements->send(4, 10));
        // somebody who registers now was not meant
        $this->players(13, 13);
        $this->assertSame([MailAnnouncement::RUNNING, 4, 11], $this->state($id));

        $this->assertSame(0, Artisan::call('xgp:announcements:send'));
        $this->assertSame(0, $this->announcements->send(100, 10));

        $this->assertSame([MailAnnouncement::DONE, 11, 11], $this->state($id));
        $this->assertSame(array_map(static fn (int $n): string => 'p' . $n . '@example.com', [1, 2, 4, 5, 6, 7, 8, 9, 10, 11, 12]), $this->got);
    }

    public function testARefusedAddressStopsNobodyElse(): void
    {
        Exceptions::fake();
        $this->refused = ['p2@example.com', 'p12@example.com'];
        $id = $this->announcements->add('News', 'x', time())->id;

        $this->assertSame(9, $this->announcements->send(100, 10));

        $this->assertSame([MailAnnouncement::DONE, 9, 11], $this->state($id));
        $this->assertSame(2, MailAnnouncement::findOrFail($id)->failed);
    }

    public function testNobodyIsLeftOutWhileTheMailServerIsAway(): void
    {
        Exceptions::fake();
        $id = $this->announcements->add('News', 'x', time())->id;
        $this->announcements->send(3, 10);
        $this->down = true;

        $this->assertSame(0, $this->announcements->send(100, 10));
        $this->assertSame([MailAnnouncement::RUNNING, 3, 11], $this->state($id));
        $this->assertSame([1, 0], [MailAnnouncement::findOrFail($id)->tries, MailAnnouncement::findOrFail($id)->failed]);

        $this->down = false;
        $this->announcements->send(100, 10);
        $this->assertSame([MailAnnouncement::DONE, 11, 11], $this->state($id));
        $this->assertCount(11, array_unique($this->got));

        // away for good: it ends some time
        $this->down = true;
        $id = $this->announcements->add('News', 'x', time())->id;
        MailAnnouncement::whereKey($id)->update(['tries' => 60]);
        $this->announcements->send(100, 10);
        $this->assertSame([MailAnnouncement::DONE, 0, 11], $this->state($id));
        $this->assertSame(11, MailAnnouncement::findOrFail($id)->failed);
    }

    public function testASecondRunAtTheSameTimeSendsNothing(): void
    {
        $this->announcements->add('News', 'x', time());
        $lock = Cache::lock('mail_announcements', 60);
        $this->assertTrue($lock->get());

        $this->assertSame(0, $this->announcements->send(100, 10));
        $lock->release();
        $this->assertSame(11, $this->announcements->send(100, 10));
    }

    public function testTheAdminSendsSeesTheProgressAndCancels(): void
    {
        $this->players(14, 80);
        DB::table('users')->where('id', 1)->update(['authlevel' => 3]);
        $admin = User::findOrFail(1);
        $this->withoutMiddleware(\App\Http\Middleware\RequireTwoFactor::class);

        $this->actingAs($admin)->post('/admin/announcement', ['subject' => 'Season', 'text' => "Hi %player%\n<b>x</b>", 'message' => 'on', 'mail' => 'on', 'color-picker' => '#00ff00'])
            ->assertRedirect(route('admin.announcement'));

        // 50 with the click, the rest later; the message in the game for all
        $this->assertCount(50, $this->got);
        $this->assertSame(78, DB::table('messages')->count());
        $text = DB::table('messages')->where('message_receiver', 14)->value('message_text');
        $this->assertSame("<font color=\"#00ff00\">Hi <strong>p14</strong><br />\n&lt;b&gt;x&lt;/b&gt;</font>", $text);
        $this->assertSame(0, DB::table('messages')->where('message_receiver', 3)->count());

        $id = MailAnnouncement::firstOrFail()->id;
        $this->actingAs($admin)->get('/admin/announcement')->assertOk()->assertSee('50 / 78')->assertSee(route('admin.announcement.cancel', $id));
        $this->actingAs($admin)->post(route('admin.announcement.cancel', $id))->assertRedirect();
        $this->assertSame(0, $this->announcements->send(100, 10));
        $this->assertSame([MailAnnouncement::CANCELLED, 50, 78], $this->state($id));

        $this->announcements->prune(time() + 91 * 86400);
        $this->assertSame(0, MailAnnouncement::count());
    }

    public function testTheMailNamesThePlayer(): void
    {
        Mail::fake();
        $this->announcements->add('News', 'Hello %player%', time());
        $this->announcements->send(1, 10);

        Mail::assertSent(Announcement::class, static fn (Announcement $mail): bool => $mail->hasTo('p1@example.com') && $mail->hasSubject('News') && preg_match('#Hello <strong[^>]*>p1</strong>#', $mail->render()) === 1);
    }

    /**
     * Regression: the line breaks were lost, and after a blank line and an
     * indented one the rest of the mail, button and all, came out as code.
     */
    public function testTheMailKeepsTheLinesAndTheButton(): void
    {
        Mail::fake();
        $this->announcements->add('News', "One\r\n\r\n    Two <b>x</b>", time());
        $this->announcements->send(1, 10);

        Mail::assertSent(Announcement::class, static function (Announcement $mail): bool {
            $html = $mail->render();

            return preg_match('#One<br[^>]*><br[^>]*>\s*Two &lt;b&gt;x&lt;/b&gt;</td>#', $html) === 1 && !str_contains($html, '<code') && str_contains($html, 'button-primary');
        });
    }

    /**
     * Regression: an address nobody confirmed may be a stranger's.
     */
    public function testAnUnconfirmedAddressGetsNoMail(): void
    {
        DB::table('options')->updateOrInsert(['name' => \App\Services\Account\EmailVerification::OPTION], ['value' => '1']);
        $this->app->forgetScopedInstances();
        DB::table('users')->where('id', '>', 2)->update(['email_verified_at' => null]);
        DB::table('users')->where('id', 4)->update(['authlevel' => 3]);
        $announcements = app(MailAnnouncements::class);

        $this->assertSame(3, $announcements->add('News', 'x', time())->total);
        $announcements->send(100, 10);
        $this->assertSame(['p1@example.com', 'p2@example.com', 'p4@example.com'], $this->got);
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private function state(int $id): array
    {
        $announcement = MailAnnouncement::findOrFail($id);

        return [$announcement->status, $announcement->sent, $announcement->total];
    }

    private function players(int $from, int $to): void
    {
        foreach (range($from, $to) as $id) {
            DB::table('users')->insert(['id' => $id, 'name' => 'p' . $id, 'email' => 'p' . $id . '@example.com', 'password' => 'x', 'home_planet_id' => $id, 'current_planet' => $id, 'email_verified_at' => '2026-01-01 00:00:00']);
        }
    }
}
