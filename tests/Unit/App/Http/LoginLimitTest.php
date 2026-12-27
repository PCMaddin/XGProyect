<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http;

use App\Http\Middleware\VerifyCsrfToken;
use App\Providers\RouteServiceProvider;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;

/**
 * Regression: the sign-in counted the tries for the account alone, so a
 * stranger's five wrong passwords a minute kept its player out; and the
 * account was read from either form's field, so the other field hid whose
 * password was guessed.
 */
#[CoversClass(RouteServiceProvider::class)]
class LoginLimitTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Cache::flush();
    }

    public function testAStrangerDoesNotLockThePlayerOut(): void
    {
        for ($try = 0; $try < 5; $try++) {
            $this->guess('198.51.100.1', ['username' => 'victim@example.com'])->assertRedirect();
        }

        $this->guess('198.51.100.1', ['username' => 'victim@example.com'])->assertTooManyRequests();
        // written otherwise, the same account to the database
        $this->guess('198.51.100.1', ['username' => 'VÍCTIM@example.com'])->assertTooManyRequests();
        $this->guess('203.0.113.9', ['username' => 'victim@example.com'])->assertRedirect();
    }

    public function testTheOtherFormsFieldHidesNoAccount(): void
    {
        for ($try = 0; $try < 5; $try++) {
            $this->guess('198.51.100.2', ['inputEmail' => 'boss@example.com', 'inputPassword' => 'wrong-one', 'username' => 'decoy' . $try], '/admin/login')->assertRedirect();
        }

        $this->guess('198.51.100.2', ['inputEmail' => 'boss@example.com', 'inputPassword' => 'wrong-one', 'username' => 'decoy9'], '/admin/login')->assertTooManyRequests();
    }

    /**
     * @param array<string, string> $data
     *
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function guess(string $address, array $data, string $path = '/login'): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address])->post($path, $data + ['password' => 'wrong-password']);
    }
}
