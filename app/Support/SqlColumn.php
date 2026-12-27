<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A column's name as raw SQL needs it: quoted, with the table prefix on its
 * alias ("p.planet_metal" becomes `xgp_p`.`planet_metal`). Anything that
 * does not look like a column is refused, so what comes back is as safe as
 * a text written in the code (literal-string is what Laravel asks for).
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
final class SqlColumn
{
    /**
     * @return literal-string
     */
    public static function name(string $column): string
    {
        if (preg_match('/^(?:[a-z][a-z0-9_]{0,63}\.)?[a-z][a-z0-9_]{0,63}$/D', $column) !== 1) {
            throw new InvalidArgumentException('Not a column: ' . $column);
        }

        /** @var literal-string $name checked above */
        $name = DB::getQueryGrammar()->wrap($column);

        return $name;
    }
}
