<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * When the confirmation of a purchase went out: those that did not (the
     * mail server was away) are sent again. Older orders count as confirmed.
     */
    public function up(): void
    {
        if (Schema::hasColumn('dark_matter_orders', 'receipt_sent_at')) {
            return;
        }

        Schema::table('dark_matter_orders', function (Blueprint $table) {
            $table->unsignedInteger('receipt_sent_at')->nullable();
        });

        DB::table('dark_matter_orders')->whereNotNull('paid_at')->update(['receipt_sent_at' => DB::raw('paid_at')]);
    }

    public function down(): void
    {
        Schema::table('dark_matter_orders', function (Blueprint $table) {
            $table->dropColumn('receipt_sent_at');
        });
    }
};
