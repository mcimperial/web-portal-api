<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cm_billing_records', function (Blueprint $table): void {
            $table->string('employee_id_column_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cm_billing_records', function (Blueprint $table): void {
            $table->dropColumn('employee_id_column_key');
        });
    }
};
