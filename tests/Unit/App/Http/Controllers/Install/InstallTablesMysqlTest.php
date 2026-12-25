<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Install;

use App\Http\Controllers\Install\Steps\FinalController;
use App\Http\Controllers\Install\Steps\TablesController;
use App\Models\User;
use App\Services\InstallTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\MysqlTestCase;

/**
 * The web installer creates its tables next to those of other programs and
 * never touches a game that exists; the last step needs the others.
 *
 * Regression: opening /install/tables emptied the whole database, and
 * /install/final closed the installer without tables or an administrator.
 */
#[CoversClass(TablesController::class)]
#[CoversClass(FinalController::class)]
#[CoversClass(InstallTables::class)]
class InstallTablesMysqlTest extends MysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'false', 'version.files' => '4.0.0', 'session.driver' => 'file']);
        // that of the installer, or the session of a test is not the page's
        Session::setDefaultDriver('file');
        DB::statement('CREATE TABLE other_program (id INT)');
    }

    public function testAnExistingGameIsNotTouched(): void
    {
        $this->player();
        DB::table('options')->insert(['name' => 'game_name', 'value' => 'Mine']);

        $this->get('/install/tables')->assertOk()->assertSee(__('install/install.tables_not_empty'))->assertSessionMissing('db_installed');

        $this->assertSame(['Mine', 1], [DB::table('options')->sole()->value, User::count()]);
    }

    public function testTheTablesAreCreatedNextToThoseOfOtherPrograms(): void
    {
        app(InstallTables::class)->drop();
        $this->assertSame([], app(InstallTables::class)->existing());

        $this->get('/install/tables')->assertOk()->assertSessionHas('db_installed');

        $this->assertTrue(app(InstallTables::class)->complete());
        $this->assertSame(1, count(DB::select("SHOW TABLES LIKE 'other_program'")));

        // the session got lost before the administrator was created
        $this->flushSession();
        $this->get('/install/tables')->assertOk()->assertSessionHas('db_installed')->assertDontSee(__('install/install.tables_not_empty'));
    }

    public function testAFailedTryOfTheSameSessionStartsOver(): void
    {
        Schema::drop('options');

        $this->withSession(['tables_started' => true])->get('/install/tables')->assertOk()->assertSessionHas('db_installed');

        $this->assertTrue(app(InstallTables::class)->complete());
        $this->assertSame(1, count(DB::select("SHOW TABLES LIKE 'other_program'")));
    }

    public function testTheLastStepNeedsTheTablesAndAnAdministrator(): void
    {
        $this->get('/install/final')->assertRedirect(route('install.step.tables'));

        DB::table('options')->insert(['name' => 'game_name', 'value' => 'Mine']);
        $this->player();

        $this->get('/install/final')->assertRedirect(route('install.step.admin'));
    }

    private function player(): void
    {
        User::create(['name' => 'Player', 'email' => 'player@example.com', 'password' => 'secret-password', 'home_planet_id' => 1, 'current_planet' => 1]);
    }
}
