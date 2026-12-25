<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * How much dark matter a refund or chargeback took back: a chargeback
     * decided for the shop gives exactly that back.
     */
    public function up(): void
    {
        Schema::table('dark_matter_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('dark_matter_orders', 'taken_back')) {
                $table->unsignedInteger('taken_back')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('dark_matter_orders', function (Blueprint $table) {
            $table->dropColumn('taken_back');
        });
    }
};
