<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Services\Instances\InstanceContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Hashing\Hasher;

/**
 * The password a signed-in player confirms a change with: five wrong ones
 * in a quarter of an hour, on all these pages together. Without a limit an
 * open session (a shared computer) was enough to guess it.
 */
class PasswordCheck
{
    private const ATTEMPTS = 5;

    private const SECONDS = 900;

    public function __construct(
        private RateLimiter $limiter,
        private Hasher $hasher,
        private InstanceContext $context,
    ) {
    }

    /**
     * What to tell the player, null when the password is right.
     *
     * @param string $wrong the text key for a wrong password
     */
    public function refusal(int $userId, string $hash, string $password, string $wrong): ?string
    {
        $key = $this->context->key('password-check:' . $userId);

        if ($this->limiter->tooManyAttempts($key, self::ATTEMPTS)) {
            return (string) __('auth.throttle', ['seconds' => $this->limiter->availableIn($key)]);
        }

        if (!$this->hasher->check($password, $hash)) {
            $this->limiter->hit($key, self::SECONDS);

            return (string) __($wrong);
        }

        $this->limiter->clear($key);

        return null;
    }
}
