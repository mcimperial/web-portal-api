<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cm_enrollment', function (Blueprint $table): void {
            $table->string('employee_id_case', 10)->default('ORIGINAL');
        });
    }

    public function down(): void
    {
        Schema::table('cm_enrollment', function (Blueprint $table): void {
            $table->dropColumn('employee_id_case');
        });
    }
};
