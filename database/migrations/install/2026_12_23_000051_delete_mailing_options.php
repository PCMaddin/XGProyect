<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * The settings of a page the game never read: mails go out as .env says
     * (MAIL_...). A password typed there lay in the database unencrypted.
     */
    public function up(): void
    {
        DB::table('options')->where('name', 'like', 'mailing\\_%')->delete();
    }

    public function down(): void
    {
        // nothing read them
    }
};
