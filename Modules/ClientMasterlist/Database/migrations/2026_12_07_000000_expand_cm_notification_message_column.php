<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE cm_notification MODIFY message LONGTEXT NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE cm_notification MODIFY message TEXT NOT NULL');
    }
};
