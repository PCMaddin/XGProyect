<?php

declare(strict_types=1);

namespace Tests\Unit\App\Exceptions;

use App\Exceptions\Handler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * Regression: a failed query wrote its values (addresses, password hashes)
 * into the log and to the operators, and a form sent back put passwords
 * typed under other names into the session.
 */
#[CoversClass(Handler::class)]
class SecretsStayOutTest extends TestCase
{
    public function testAFailedQueryDoesNotTellItsValues(): void
    {
        config(['database.connections.secrets' => ['database' => ':memory:'] + (array) config('database.connections.sqlite')]);

        try {
            DB::connection('secrets')->table('nowhere')->insert(['email' => 'secret@example.com']);
            $this->fail('The table does not exist.');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('secret@example.com', $e->getMessage());
        }

        $this->assertTrue(config('database.connections.mysql.mask_bindings_in_exception_messages'));
    }

    public function testNoPasswordIsKeptForTheFormSentBack(): void
    {
        $request = Request::create('/admin/login', 'POST', ['inputEmail' => 'a@example.com', 'inputPassword' => 'hidden', 'admin_password' => 'hidden', 'password-confirm' => 'hidden']);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        app(Handler::class)->render($request, ValidationException::withMessages(['inputEmail' => 'no']));

        $this->assertSame(['inputEmail' => 'a@example.com'], $request->session()->get('_old_input'));
    }
}
