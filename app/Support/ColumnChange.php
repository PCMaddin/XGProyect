<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Query\Expression;
use InvalidArgumentException;

/**
 * What an update does to a number the row already holds: "`metal` + 500".
 * The database computes it, so two at once never undo each other. The only
 * place that puts a column and an amount into SQL: the column must look
 * like one (SqlColumn), the amount is a finite number.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
final class ColumnChange
{
    /**
     * @return Expression<literal-string>
     */
    public static function add(string $column, int | float $amount): Expression
    {
        return self::expression(SqlColumn::name($column) . ' + ' . self::number($amount));
    }

    /**
     * @return Expression<literal-string>
     */
    public static function take(string $column, int | float $amount): Expression
    {
        return self::expression(SqlColumn::name($column) . ' - ' . self::number($amount));
    }

    /**
     * Takes away, but never below zero.
     *
     * @return Expression<literal-string>
     */
    public static function takeDownToZero(string $column, int | float $amount): Expression
    {
        $column = SqlColumn::name($column);
        $amount = self::number($amount);

        return self::expression("CASE WHEN {$column} > {$amount} THEN {$column} - {$amount} ELSE 0 END");
    }

    /**
     * Adds (or takes away a negative amount), but never below the least.
     *
     * @return Expression<literal-string>
     */
    public static function addAtLeast(string $column, int | float $amount, int $least): Expression
    {
        $column = SqlColumn::name($column);
        $amount = self::number($amount);

        return self::expression("CASE WHEN {$column} + {$amount} < {$least} THEN {$least} ELSE {$column} + {$amount} END");
    }

    private static function number(int | float $amount): string
    {
        if (!is_finite($amount)) {
            throw new InvalidArgumentException('Not a finite amount');
        }

        // in brackets: a negative amount after a minus would start a comment;
        // all digits: a float as text has 14, short of what big stocks hold
        return '(' . (is_float($amount) ? var_export($amount, true) : $amount) . ')';
    }

    /**
     * @return Expression<literal-string>
     */
    private static function expression(string $sql): Expression
    {
        /** @var literal-string $sql a checked column and a number, nothing else */
        return new Expression($sql);
    }
}
