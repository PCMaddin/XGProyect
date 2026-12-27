<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Announcements by mail: the scheduler sends them a part at a time and
     * notes here how far it came.
     */
    public function up(): void
    {
        if (!Schema::hasTable('mail_announcements')) {
            Schema::create('mail_announcements', function (Blueprint $table) {
                $table->id();
                $table->string('subject', 100);
                $table->text('text');
                // the players up to here when it was written; new ones get none
                $table->unsignedInteger('to_user_id');
                $table->unsignedInteger('last_user_id')->default(0);
                $table->unsignedInteger('total');
                $table->unsignedInteger('sent')->default(0);
                $table->unsignedInteger('failed')->default(0);
                // runs in a row the mail server took nothing
                $table->unsignedInteger('tries')->default(0);
                $table->string('status', 16)->index();
                $table->unsignedInteger('created_at');
                $table->unsignedInteger('finished_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_announcements');
    }
};
