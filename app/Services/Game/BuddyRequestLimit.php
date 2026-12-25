<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Services\Instances\InstanceContext;
use Closure;
use Illuminate\Cache\RateLimiter;

/**
 * Buddy requests sent and taken back in a loop filled an inbox: ten a
 * minute, and three messages a day to the same player.
 */
class BuddyRequestLimit
{
    private const PER_MINUTE = 10;

    private const MESSAGES_PER_DAY = 3;

    public function __construct(private RateLimiter $limiter, private InstanceContext $context)
    {
    }

    /**
     * The text key of what keeps the request from being sent, or null.
     */
    public function refusal(int $sender, bool $exists): ?string
    {
        if ($exists) {
            return 'game/buddies.bu_request_exists';
        }

        return $this->take((string) $sender, self::PER_MINUTE, 60, static fn (): bool => true) ? null : 'game/chat.pm_too_many';
    }

    /**
     * Writes to the receiver, unless there were enough messages today; the
     * invitations to a joint attack count on their own.
     *
     * @param Closure(): mixed $message
     */
    public function write(int $sender, int $receiver, Closure $message, string $about = 'buddy-requests'): void
    {
        $this->take($sender . ':' . $receiver, self::MESSAGES_PER_DAY, 86400, $message, $about);
    }

    /**
     * @param Closure(): mixed $work
     */
    private function take(string $key, int $attempts, int $seconds, Closure $work, string $about = 'buddy-requests'): bool
    {
        return $this->limiter->attempt($this->context->key($about . ':' . $key), $attempts, $work, $seconds) !== false;
    }
}
