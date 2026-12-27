<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Http\Request;

class IndexController extends BaseController
{
    public function __invoke(Request $request): View | Factory
    {
        return view(
            'admin.index',
            [
                'redirect' => is_string($redirect = $request->query('redirect')) ? $redirect : null,
            ]
        );
    }
}
