<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Admin\StaffRanks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages that change a player's research, premium, planets and moons:
 * an admin changes anybody, everyone else only players below their rank,
 * and never themselves. Only the account's own page asked for that.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class RequireHigherRank
{
    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $target = $request->route('user');

        if (!$request->isMethodSafe()) {
            abort_unless($actor instanceof User && $target instanceof User && StaffRanks::mayChange($actor, $target), 403);
        }

        return $next($request);
    }
}
