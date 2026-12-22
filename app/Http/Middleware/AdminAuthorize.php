<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Enumerators\UserRanksEnumerator as UserRanks;
use App\Models\User;
use App\Services\SettingsService;
use Closure;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use App\Libraries\Adm\Permissions;

/**
 * The admin area is for the staff only, each page for the ranks the
 * permissions name.
 *
 * Bugfix: the start page and the search asked for no rank at all, so any
 * player could search the names and e-mail addresses of all the others.
 */
class AdminAuthorize
{
    /** open to every rank of the staff */
    private const ALWAYS_ALLOWED = ['home', 'search'];

    public function __construct(
        private readonly SettingsService $settingsService,
        private readonly Guard $auth,
    ) {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $user = $this->auth->user();

        if (!$user instanceof User || (int) $user->authlevel < UserRanks::GO) {
            abort(403);
        }

        $action = $request->route()?->getAction();

        if (!is_array($action)) {
            abort(403);
        }

        $controller = $action['controller'] ?? null;

        if (!is_string($controller)) {
            abort(403);
        }

        // Strip method suffix (e.g. "App\...\HomeController@index" → "HomeController")
        $classOnly = explode('@', $controller)[0];
        $lastSegment = strrchr($classOnly, '\\');

        if ($lastSegment !== false) {
            $module = strtolower(
                str_ireplace('controller', '', substr($lastSegment, 1))
            );

            if (in_array($module, self::ALWAYS_ALLOWED, true)) {
                return $next($request);
            }

            $permissions = new Permissions($this->settingsService->getString('admin_permissions'));

            if ($permissions->isAccessAllowed($module, (int) $user->authlevel)) {
                return $next($request);
            }
        }

        abort(403);
    }
}
