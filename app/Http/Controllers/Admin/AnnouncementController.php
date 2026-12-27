<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\AnnouncementRequest;
use App\Models\User;
use App\Services\Admin\MailAnnouncements;
use App\Services\FormatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Core\Enumerators\MessagesEnumerator;
use App\Core\Enumerators\UserRanksEnumerator as UserRanks;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class AnnouncementController extends BaseController
{
    /** mails sent with the click itself; the scheduler sends the rest */
    private const AT_ONCE = 50;

    private const AT_ONCE_SECONDS = 10;

    /** so many messages in one INSERT */
    private const CHUNK = 200;

    public function __construct(
        private readonly FormatService $formatService,
        private readonly MailAnnouncements $mails,
    ) {
    }

    public function index(): View
    {
        return view('admin.announcement', ['mailings' => $this->mails->latest()]);
    }

    public function send(AnnouncementRequest $request): RedirectResponse
    {
        if ($request->filled('message')) {
            $this->sendMessages($request);
        }

        if ($request->filled('mail')) {
            $this->mails->add(
                (string) $request->string('subject') ?: (string) __('admin/announcement.an_none'),
                (string) $request->string('text'),
                time()
            );
            $this->mails->send(self::AT_ONCE, self::AT_ONCE_SECONDS);
            session()->flash('info', __('admin/announcement.an_mail_started'));
        }

        return redirect()->route('admin.announcement');
    }

    public function cancel(int $id): RedirectResponse
    {
        if ($this->mails->cancel($id, time())) {
            session()->flash('success', __('admin/announcement.an_state_cancelled'));
        }

        return redirect()->route('admin.announcement');
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function sendMessages(AnnouncementRequest $request): void
    {
        $user = $request->user();

        if (!$user instanceof User) {
            return;
        }

        $pickedColor = (string) $request->string('color-picker');
        $color = $this->isValidColor($pickedColor)
            ? $pickedColor
            : $this->getMessageColor()[$user->authlevel];

        $level = (string) ((array) __('admin/global.user_level'))[$user->authlevel];
        // messages are shown as HTML: the admin's text is text, in the chosen colour
        $message = $this->formatService->customColor(nl2br(e((string) $request->string('text'))), $color);
        $row = [
            'message_sender' => (int) $user->id,
            'message_time' => time(),
            'message_type' => MessagesEnumerator::GENERAL,
            'message_from' => $this->formatService->customColor($level, $color),
            'message_subject' => $this->formatService->customColor(
                e((string) $request->string('subject') ?: (string) __('admin/announcement.an_none')),
                $color
            ),
        ];

        set_time_limit(600);
        // bots read nothing
        User::select('id', 'name')->where('user_is_bot', false)->chunkById(self::CHUNK, function (Collection $players) use ($row, $message): void {
            DB::table('messages')->insert(array_values($players->map(fn (User $player): array => $row + [
                'message_receiver' => $player->id,
                'message_text' => strtr($message, ['%player%' => $this->formatService->strongText(e($player->name))]),
            ])->all()));
        });

        session()->flash('success', __('admin/announcement.an_sent'));
    }

    private function isValidColor(string $color): bool
    {
        return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $color);
    }

    /**
     * @return array<int, string>
     */
    private function getMessageColor(): array
    {
        return [
            UserRanks::GO => 'yellow',
            UserRanks::SGO => 'skyblue',
            UserRanks::ADMIN => 'red',
        ];
    }
}
