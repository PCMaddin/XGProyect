<?php

declare(strict_types=1);

namespace Tests\Unit\App\Support;

use App\Support\ColumnChange;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

/**
 * An update changes the number a row holds, computed by the database;
 * nothing but a column name and a finite number gets into the SQL.
 */
#[CoversClass(ColumnChange::class)]
class ColumnChangeTest extends DatabaseTestCase
{
    public function testTheDatabaseComputesTheChange(): void
    {
        DB::table('deep_space_debris')->insert(['galaxy' => 1, 'system' => 1, 'metal' => 100, 'crystal' => 50, 'updated_at' => 1]);
        $after = static function (mixed $change): float {
            DB::table('deep_space_debris')->update(['metal' => 100]);
            DB::table('deep_space_debris')->update(['metal' => $change]);

            return is_numeric($value = DB::table('deep_space_debris')->value('metal')) ? (float) $value : -1.0;
        };

        $this->assertSame(130.5, $after(ColumnChange::add('metal', 30.5)));
        $this->assertSame(70.0, $after(ColumnChange::add('metal', -30)));
        $this->assertSame(60.0, $after(ColumnChange::take('metal', 40)));
        // "metal - -40" would be a comment to MariaDB without brackets
        $this->assertSame(140.0, $after(ColumnChange::take('metal', -40)));
        $this->assertSame(0.0, $after(ColumnChange::takeDownToZero('metal', 500)));
        $this->assertSame(40.0, $after(ColumnChange::takeDownToZero('metal', 60)));
        $this->assertSame(1.0, $after(ColumnChange::addAtLeast('metal', -500, 1)));
        $this->assertSame(1.0E+25, $after(ColumnChange::add('metal', 1.0E+25)));
    }

    #[DataProvider('nonsense')]
    public function testAnythingElseIsRefused(string $column, float $amount): void
    {
        $this->expectException(InvalidArgumentException::class);

        ColumnChange::add($column, $amount);
    }

    /**
     * @return array<string, array{0: string, 1: float}>
     */
    public static function nonsense(): array
    {
        return [
            'more than a column' => ['metal` = 1, `crystal', 1.0],
            'a line break after it' => ["metal\n", 1.0],
            'nothing' => ['', 1.0],
            'infinite' => ['metal', INF],
            'no number' => ['metal', NAN],
        ];
    }

    /**
     * Regression: a float as text has 14 digits; a stock of a few hundred
     * billions lost its last units with every booking.
     */
    public function testEveryDigitOfALargeAmountCounts(): void
    {
        DB::table('deep_space_debris')->insert(['galaxy' => 1, 'system' => 1, 'metal' => 0, 'crystal' => 0, 'updated_at' => 1]);
        DB::table('deep_space_debris')->update(['metal' => ColumnChange::add('metal', 123456789012345.67)]);

        $this->assertEqualsWithDelta(123456789012345.67, DB::table('deep_space_debris')->value('metal'), 0.02);
    }
}
