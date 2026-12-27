<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
        // the preferences and the nickname page: trimmed there but not when
        // signing in, a password with a space at the end locked its owner out
        'current_user_password',
        'new_user_password',
        'confirmation_user_password',
        'confirmation_email_password',
        // the texts of a language file: a space at the end is meant
        'translations.*',
    ];
}
