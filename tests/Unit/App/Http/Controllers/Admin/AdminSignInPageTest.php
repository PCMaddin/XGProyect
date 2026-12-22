<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\IndexController;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;

/**
 * The sign-in page of the admin area keeps where the admin wanted to go.
 * (Symfony 8 has no Request::get() any more: the page was an error.)
 */
#[CoversClass(IndexController::class)]
class AdminSignInPageTest extends DatabaseTestCase
{
    public function testThePageKeepsWhereTheAdminWantedToGo(): void
    {
        config(['INSTALLED' => 'true']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);

        $this->get('/admin?redirect=users')->assertOk()->assertSee('name="redirect" value="users"', false);
        $this->get('/admin')->assertOk()->assertSee('name="redirect" value=""', false);
        // a list instead of a text is no reason for an error
        $this->get('/admin?redirect[]=users')->assertOk()->assertSee('name="redirect" value=""', false);
    }
}
