<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Mail\Announcement;
use App\Models\MailAnnouncement;
use App\Models\User;
use App\Services\Account\EmailVerification;
use App\Services\FormatService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Announcements by mail, sent a part at a time: some at once with the
 * admin's click, the rest by the scheduler every minute. One page view for
 * all players ended after ten minutes, and nobody knew who had got it.
 *
 * Progress is noted after every mail, so a run that is ended goes on where
 * it was. When the mail server takes nothing at all, the same players are
 * tried again in the next run, for an hour; then they count as failed.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class MailAnnouncements
{
    /** so many failures in a row are the mail server, not the addresses */
    private const OUTAGE = 5;

    private const MAX_TRIES = 60;

    /** longer than a run takes; frees itself when a run was killed */
    private const LOCK_SECONDS = 300;

    private const KEEP_DAYS = 90;

    public function __construct(private FormatService $formatService, private EmailVerification $verification)
    {
    }

    public function add(string $subject, string $text, int $now): MailAnnouncement
    {
        $last = $this->players()->max('id');
        $last = is_numeric($last) ? (int) $last : 0;

        return MailAnnouncement::create([
            'subject' => $subject,
            'text' => $text,
            'to_user_id' => $last,
            'total' => $this->players()->where('id', '<=', $last)->count(),
            'status' => MailAnnouncement::RUNNING,
            'created_at' => $now,
        ])->refresh();
    }

    public function cancel(int $id, int $now): bool
    {
        return MailAnnouncement::whereKey($id)->where('status', MailAnnouncement::RUNNING)
            ->update(['status' => MailAnnouncement::CANCELLED, 'finished_at' => $now]) === 1;
    }

    /**
     * @return list<MailAnnouncement> newest first
     */
    public function latest(): array
    {
        return array_values(MailAnnouncement::orderByDesc('id')->limit(10)->get()->all());
    }

    /**
     * Sends the next mails: at most so many, for at most so many seconds.
     *
     * @return int how many went out
     */
    public function send(int $mails, int $seconds): int
    {
        // two runs at once would write to the same players
        $lock = Cache::lock('mail_announcements', self::LOCK_SECONDS);

        if (!$lock->get()) {
            return 0;
        }

        try {
            return $this->run($mails, microtime(true) + $seconds);
        } finally {
            $lock->release();
        }
    }

    public function prune(int $now): void
    {
        MailAnnouncement::where('finished_at', '<', $now - self::KEEP_DAYS * 86400)->delete();
    }

    private function run(int $mails, float $until): int
    {
        $sent = 0;

        foreach (MailAnnouncement::where('status', MailAnnouncement::RUNNING)->orderBy('id')->get() as $announcement) {
            if ($sent >= $mails || microtime(true) >= $until) {
                break;
            }

            $sent += $this->deliver($announcement, $mails - $sent, $until);
        }

        return $sent;
    }

    private function deliver(MailAnnouncement $announcement, int $mails, float $until): int
    {
        $sent = $failures = $last = 0;
        // after an hour without the mail server its failures count
        $outage = $announcement->tries < self::MAX_TRIES ? self::OUTAGE : PHP_INT_MAX;
        $players = $this->players()->where('id', '>', $announcement->last_user_id)->where('id', '<=', $announcement->to_user_id)
            ->orderBy('id')->limit($mails)->get(['id', 'name', 'email']);

        foreach ($players as $player) {
            if (microtime(true) >= $until || !$this->running($announcement)) {
                break;
            }

            $last = $player->id;

            if (!$this->mail($announcement, $player, $failures === 0)) {
                if (++$failures >= $outage) {
                    break;
                }

                continue;
            }

            $sent++;
            $this->note($announcement, $last, 1, $failures);
            $failures = 0;
        }

        if ($failures > 0 && $this->isOutage($announcement, $failures, $sent)) {
            $announcement->increment('tries');

            return $sent;
        }

        if ($failures > 0) {
            $this->note($announcement, $last, 0, $failures);
        }

        $this->finish($announcement);

        return $sent;
    }

    /**
     * Many failed in a row, or the last ones and nobody got a mail: these
     * players are tried again, for an hour.
     */
    private function isOutage(MailAnnouncement $announcement, int $failures, int $sent): bool
    {
        return $announcement->tries < self::MAX_TRIES && ($failures >= self::OUTAGE || $sent === 0);
    }

    private function mail(MailAnnouncement $announcement, User $player, bool $report): bool
    {
        try {
            Mail::to($player->email, $player->name)->send(new Announcement(
                $announcement->subject,
                $this->content($announcement->text, $player->name)
            ));

            return true;
        } catch (Throwable $e) {
            // of a row of failures the first says it all
            if ($report) {
                report($e);
            }

            return false;
        }
    }

    private function note(MailAnnouncement $announcement, int $last, int $sent, int $failed): void
    {
        $announcement->last_user_id = $last;
        $announcement->sent += $sent;
        $announcement->failed += $failed;
        $announcement->tries = $sent > 0 ? 0 : $announcement->tries;
        $announcement->save();
    }

    private function finish(MailAnnouncement $announcement): void
    {
        if ($this->players()->where('id', '>', $announcement->last_user_id)->where('id', '<=', $announcement->to_user_id)->exists()) {
            return;
        }

        // not over one that was cancelled meanwhile
        MailAnnouncement::whereKey($announcement->id)->where('status', MailAnnouncement::RUNNING)
            ->update(['status' => MailAnnouncement::DONE, 'finished_at' => time()]);
    }

    private function running(MailAnnouncement $announcement): bool
    {
        return MailAnnouncement::whereKey($announcement->id)->where('status', MailAnnouncement::RUNNING)->exists();
    }

    /**
     * Bots read nothing, and their addresses do not exist. An address still
     * to be confirmed may be somebody else's, who never signed up.
     *
     * @return Builder<User>
     */
    private function players(): Builder
    {
        $players = User::query()->where('user_is_bot', false);

        if ($this->verification->required()) {
            $players->where(static fn (Builder $query): Builder => $query->whereNotNull('email_verified_at')->orWhere('authlevel', '>', 0));
        }

        return $players;
    }

    /**
     * The text as written, as the message in the game has it. On one line:
     * a blank line would end the HTML in the mail's Markdown, and the rest
     * with the button came out as code.
     */
    private function content(string $text, string $name): string
    {
        $html = str_replace(["\r\n", "\n", "\r"], '<br>', e($text));

        return strtr($html, ['%player%' => $this->formatService->strongText(e($name))]);
    }
}
