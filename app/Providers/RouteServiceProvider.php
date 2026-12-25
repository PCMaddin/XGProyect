<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Instances\InstanceContext;
use App\Services\Operators\OperatorLogin;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            Route::middleware('install')
                ->group(base_path('routes/install.php'));

            Route::middleware('operator')
                ->prefix('operator')
                ->group(base_path('routes/operator.php'));

            // before the game's catch-all route
            Route::middleware('webhook')
                ->group(base_path('routes/webhooks.php'));

            Route::middleware('game')
                ->group(base_path('routes/game.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // signing in to the game or the admin area: few tries per address,
        // and per account from one address (against guessing). Counted for
        // the account alone, five requests a minute of a stranger kept its
        // player out; from many addresses at once (lists of leaked
        // passwords) an account has a wider limit.
        RateLimiter::for('login', function (Request $request) {
            // the field this form reads: the other one is not looked at
            $account = self::account($request->input($request->routeIs('admin.login') ? 'inputEmail' : 'username'));

            return [
                Limit::perMinute(20)->by('ip:' . $request->ip()),
                Limit::perMinute(5)->by('from:' . $request->ip() . '|' . $account),
                Limit::perMinute(60)->by('account:' . $account),
            ];
        });

        // the form of the link in the mail: the token cannot be guessed. Not
        // with the mails: who asked for five could not use the last one
        RateLimiter::for('reset', fn (Request $request) => Limit::perMinute(10)->by('ip:' . $request->ip()));

        // the second step of signing in; the wrong codes count on their own
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(20)->by('ip:' . $request->ip()));

        // each of these for itself and per universe ("throttle:5,60" counts
        // every route of a player together)
        foreach (['verify-link' => [20, 1], 'verify-resend' => [3, 60], 'bug-report' => [5, 60], 'privacy-export' => [10, 60]] as $name => [$tries, $minutes]) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinutes($minutes, $tries)
                ->by(app(InstanceContext::class)->key(($request->user()->id ?? 'ip') . ':' . $request->ip())));
        }

        // new accounts: a few per address and hour (second accounts cost effort)
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(5)->by('ip:' . $request->ip()));

        // reset mails: no flood of mails to an address
        RateLimiter::for('recover', function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(5)->by('ip:' . $request->ip()),
                Limit::perHour(5)->by(app(InstanceContext::class)->key('email:' . self::account($email))),
            ];
        });

        // the operators' sign-in: few tries per address, and per account as
        // for the players (from one address few, from all together more: a
        // stranger must not keep an operator out)
        RateLimiter::for('operator-login', function (Request $request) {
            $account = self::account($request->input('email'));

            return [
                Limit::perMinute(10)->by('ip:' . $request->ip()),
                Limit::perMinute(5)->by('from:' . $request->ip() . '|' . $account),
                Limit::perMinute(30)->by('email:' . $account),
            ];
        });

        // the code names no account: it counts for the operator whose
        // password was right in this session, whatever else the request
        // says (an e-mail in it got round this)
        RateLimiter::for('operator-code', fn (Request $request) => [
            Limit::perMinute(10)->by('ip:' . $request->ip()),
            Limit::perMinute(5)->by('operator:' . OperatorLogin::pendingId($request)),
        ]);
    }

    /**
     * The account a sign-in names, as the database compares it: without
     * case and accents (é and e are the same address to it, and were counted
     * apart here).
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private static function account(mixed $name): string
    {
        return is_string($name) ? mb_substr(Str::lower(Str::transliterate(trim($name))), 0, 254) : '';
    }
}
