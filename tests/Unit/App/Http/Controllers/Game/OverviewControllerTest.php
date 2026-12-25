<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Game;

use App\Http\Controllers\Game\OverviewController;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use Tests\TestCase;

#[CoversClass(OverviewController::class)]
class OverviewControllerTest extends TestCase
{
    public function testPutOverwritesWithRenderedContentButKeepsEmptySlots(): void
    {
        $controller = app(OverviewController::class);
        $method = new ReflectionMethod(OverviewController::class, 'put');

        $rows = [];
        $steps = [
            'an empty result only initialises the slot' => ['', ''],
            'a rendered table fills the slot' => ['<fleet-a>', '<fleet-a>'],
            'a later rendered table for the same slot overwrites it (last write wins)' => ['<fleet-b>', '<fleet-b>'],
            'an empty result does not wipe an already-rendered slot' => ['', '<fleet-b>'],
        ];

        foreach ($steps as $rule => [$rendered, $expected]) {
            $method->invokeArgs($controller, [&$rows, 100, 5, $rendered]);
            $this->assertSame(['100_5' => $expected], $rows, $rule);
        }
    }
}
