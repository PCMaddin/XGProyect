<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Addresses of alliances with a backslash, quotes, tags or spaces: the
     * galaxy put them into a script, where \x27 is a quote. The game
     * refuses them now.
     */
    public function up(): void
    {
        foreach (['alliance_web', 'alliance_image'] as $column) {
            foreach (DB::table('alliance')->whereNotNull($column)->where($column, '<>', '')->get(['alliance_id', $column]) as $row) {
                $values = (array) $row;
                $address = is_string($values[$column]) ? $values[$column] : '';

                if (preg_match('/[\s"\'<>\\\\]/', $address) === 1) {
                    DB::table('alliance')->where('alliance_id', $values['alliance_id'])->update([$column => '']);
                }
            }
        }
    }

    public function down(): void
    {
        // the removed addresses are not kept
    }
};
