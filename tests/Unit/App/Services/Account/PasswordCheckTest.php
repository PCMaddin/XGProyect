<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Account;

use App\Services\Account\PasswordCheck;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * Regression: with an open session the password could be guessed without
 * end on the pages that ask for it again.
 */
#[CoversClass(PasswordCheck::class)]
class PasswordCheckTest extends TestCase
{
    public function testFiveWrongPasswordsThenNotEvenTheRightOne(): void
    {
        config(['cache.default' => 'array']);
        $check = app(PasswordCheck::class);
        $hash = Hash::make('right');
        $wrong = __('game/preferences.pr_error_wrong_password');
        $try = static fn (int $user, string $password): ?string => $check->refusal($user, $hash, $password, 'game/preferences.pr_error_wrong_password');

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($wrong, $try(1, 'guess' . $i));
        }

        $this->assertNotNull($try(1, 'right'));
        $this->assertNotSame($wrong, $try(1, 'right'));
        // the next player is not locked out
        $this->assertNull($try(2, 'right'));
    }

    public function testTheRightPasswordStartsTheCountAgain(): void
    {
        config(['cache.default' => 'array']);
        $check = app(PasswordCheck::class);
        $hash = Hash::make('right');

        for ($i = 0; $i < 12; $i++) {
            $this->assertSame($i % 4 !== 3, $check->refusal(3, $hash, $i % 4 === 3 ? 'right' : 'typo', 'auth.failed') !== null);
        }
    }
}
