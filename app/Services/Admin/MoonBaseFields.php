<?php

declare(strict_types=1);

namespace App\Services\Admin;

use Illuminate\Support\Facades\DB;

/**
 * Takes the fields back that moon bases added, before a reset removes them.
 */
class MoonBaseFields
{
    public function take(): void
    {
        $moons = DB::table('planets')->join('buildings', 'building_planet_id', '=', 'planet_id')
            ->where('planet_type', 3)->where('building_mondbasis', '>', 0);

        foreach ((clone $moons)->distinct()->pluck('building_mondbasis') as $level) {
            $ids = (clone $moons)->where('building_mondbasis', $level)->pluck('planet_id');

            foreach ($ids->chunk(1000) as $chunk) {
                DB::table('planets')->whereIn('planet_id', $chunk)->decrement('planet_field_max', FIELDS_BY_MOONBASIS_LEVEL * (is_numeric($level) ? (int) $level : 0));
            }
        }
    }
}
