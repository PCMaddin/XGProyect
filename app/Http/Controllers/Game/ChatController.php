<?php

declare(strict_types=1);

namespace App\Http\Controllers\Game;

use App\Enums\Module;
use App\Services\FormatService;
use App\Services\Instances\InstanceContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use App\Core\Concerns\PreparesSql;
use App\Libraries\Functions;
use App\Libraries\Users;

/**
 * Compose and send a private message to another player.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class ChatController extends BaseController
{
    use PreparesSql;

    /** Message type handled by Functions::sendMessage for player-to-player mail. */
    private const MESSAGE_TYPE_PLAYER = 4;

    /** as the form states; a text above the column's 64 KB fails in the database */
    private const MAX_SUBJECT = 40;
    private const MAX_TEXT = 5000;

    /** the sender column has 128 characters, of which the link takes up to 78 */
    private const MAX_SENDER_NAME = 50;

    /** messages of one player per minute, to all receivers together */
    private const PER_MINUTE = 10;

    private const COLOR_SUCCESS = '#00FF00';
    private const COLOR_ERROR = '#FF0000';

    /** @var array<string, mixed> */
    private array $user = [];

    public function __construct(private FormatService $formatService)
    {
    }

    public function __invoke(Request $request): View | RedirectResponse
    {
        Functions::moduleMessage(Functions::isModuleAccesible(Module::Messages));

        $this->user = Users::getInstance()->getUserData();

        $receiverId = $request->integer('playerId');
        $receiver = $this->findReceiver($receiverId);

        if ($receiver === null) {
            return redirect('game.php?page=messages');
        }

        $state = $request->isMethod('post')
            ? $this->handleSubmission($request, $receiverId)
            : ['subject' => '', 'text' => '', 'error_text' => '', 'error_color' => ''];

        return view('chat.view', [
            'id' => $this->int($receiver, 'id'),
            'to' => e($this->str($receiver, 'name')) . ' ' . $this->formatService->prettyCoords(
                $this->int($receiver, 'planet_galaxy'),
                $this->int($receiver, 'planet_system'),
                $this->int($receiver, 'planet_planet')
            ),
            'subject' => $state['subject'],
            'text' => $state['text'],
            'error_text' => $state['error_text'],
            'error_color' => $state['error_color'],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findReceiver(int $receiverId): ?array
    {
        if ($receiverId <= 0) {
            return null;
        }

        $row = DB::selectOne(
            $this->prepareSql(
                'SELECT
                    u.`id`,
                    u.`name`,
                    p.`planet_galaxy`,
                    p.`planet_system`,
                    p.`planet_planet`
                FROM `' . USERS . '` AS u
                LEFT JOIN `' . PLANETS . '` AS p ON p.`planet_id` = u.`home_planet_id`
                WHERE u.`id` = ?;'
            ),
            [$receiverId]
        );

        return is_object($row) ? get_object_vars($row) : null;
    }

    /**
     * @return array{subject: string, text: string, error_text: string, error_color: string}
     */
    private function handleSubmission(Request $request, int $receiverId): array
    {
        $rawSubject = $request->input('subject');
        $rawText = $request->input('text');

        $subject = is_string($rawSubject) ? mb_substr(trim($rawSubject), 0, self::MAX_SUBJECT) : '';
        $text = is_string($rawText) ? mb_substr(trim($rawText), 0, self::MAX_TEXT) : '';

        $error = $this->sendingError($subject, $text);

        if ($error !== null) {
            return [
                'subject' => $subject,
                'text' => $text,
                'error_text' => (string) __('game/chat.' . $error),
                'error_color' => self::COLOR_ERROR,
            ];
        }

        Functions::sendMessage(
            $receiverId,
            $this->int($this->user, 'id'),
            0,
            self::MESSAGE_TYPE_PLAYER,
            e(mb_substr($this->str($this->user, 'name'), 0, self::MAX_SENDER_NAME)) . ' ' . $this->formatService->prettyCoords(
                $this->int($this->user, 'galaxy'),
                $this->int($this->user, 'system'),
                $this->int($this->user, 'planet')
            ),
            // messages are shown as HTML: escape the player's input
            e($subject),
            e($text)
        );

        return [
            'subject' => '',
            'text' => '',
            'error_text' => __('game/chat.pm_msg_sended'),
            'error_color' => self::COLOR_SUCCESS,
        ];
    }

    /**
     * The text key of what keeps the message from being sent, or null. A
     * complete message counts towards the sender's limit.
     */
    private function sendingError(string $subject, string $text): ?string
    {
        $missing = $this->missingField($subject, $text);

        if ($missing !== null) {
            return 'pm_no_' . $missing;
        }

        return RateLimiter::attempt(app(InstanceContext::class)->key('private-messages:' . $this->int($this->user, 'id')), self::PER_MINUTE, static fn (): bool => true)
            ? null
            : 'pm_too_many';
    }

    /**
     * Returns the name of the first required field that is empty, or null when both are present.
     */
    private function missingField(string $subject, string $text): ?string
    {
        if ($subject === '') {
            return 'subject';
        }

        if ($text === '') {
            return 'text';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function int(array $row, string $key): int
    {
        $value = $row[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function str(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
