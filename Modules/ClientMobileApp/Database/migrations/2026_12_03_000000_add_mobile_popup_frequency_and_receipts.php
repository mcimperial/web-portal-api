<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->table('mobile_popups', function (Blueprint $table) {
            $table->string('display_frequency', 30)->default('every_open');
        });

        Schema::connection('mysql')->create('mobile_popup_receipts', function (Blueprint $table) {
            $table->foreignId('mobile_popup_id')->constrained('mobile_popups')->cascadeOnDelete();
            $table->foreignId('mobile_user_id')->constrained('mobile_users')->cascadeOnDelete();
            $table->timestamp('seen_at');
            $table->primary(['mobile_popup_id', 'mobile_user_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists('mobile_popup_receipts');
        Schema::connection('mysql')->table('mobile_popups', function (Blueprint $table) {
            $table->dropColumn('display_frequency');
        });
    }
};
