<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->table('mobile_users', function (Blueprint $table) {
            $table->string('terms_of_use_version', 30)->nullable();
            $table->timestamp('terms_of_use_accepted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->table('mobile_users', function (Blueprint $table) {
            $table->dropColumn(['terms_of_use_version', 'terms_of_use_accepted_at']);
        });
    }
};
