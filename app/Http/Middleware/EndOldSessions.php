<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SessionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A new password ends every other session, also on /admin and /account.
 * The game pages check the session's fingerprint themselves (Users); the
 * other pages only knew the player's id, so a stolen session went on there
 * after the player had set a new password.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class EndOldSessions
{
    public function __construct(private SessionService $sessions)
    {
    }

    /**
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $stored = $request->hasSession() ? $request->session()->get('user_password') : null;

        // nobody signed in: no player is read from the database
        if (is_string($stored) && $stored !== '') {
            $user = Auth::user();

            if ($user instanceof User && !$this->sessions->matches($user->password, $stored)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return $next($request);
    }
}
