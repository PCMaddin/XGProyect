<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class AdminAuthenticate extends Middleware
{
    /**
     * Get the path the user should be redirected to when they are not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        if ($request->expectsJson()) {
            return null;
        }

        // the page with the form (the sign-in itself is POST only: an ended
        // session led to an error page), and from there back to this page
        return route('admin.index', $request->isMethod('get') ? ['redirect' => str($request->path())->after('admin/')->toString()] : []);
    }
}
