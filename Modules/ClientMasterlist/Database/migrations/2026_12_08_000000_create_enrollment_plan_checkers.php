<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cm_enrollment_plan_checkers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('cm_enrollment')->cascadeOnDelete();
            $table->string('name');
            $table->string('legacy_rule')->nullable();
            $table->timestamps();
            $table->unique(['enrollment_id', 'name']);
        });

        $existing = DB::table('cm_notification')
            ->join('cm_enrollment', 'cm_enrollment.id', '=', 'cm_notification.enrollment_id')
            ->whereNotNull('cm_notification.plan_check')
            ->select('cm_notification.enrollment_id', 'cm_notification.plan_check')
            ->distinct()
            ->get();

        foreach ($existing as $notification) {
            $name = strtoupper(trim($notification->plan_check));
            if ($name === '' || in_array($name, ['NONE', 'BLANK', 'NULL'], true)) {
                continue;
            }
            if (DB::table('cm_enrollment_plan_checkers')
                ->where('enrollment_id', $notification->enrollment_id)
                ->where('name', $name)
                ->exists()) {
                continue;
            }
            DB::table('cm_enrollment_plan_checkers')->insert([
                'enrollment_id' => $notification->enrollment_id,
                'name' => $name,
                'legacy_rule' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cm_enrollment_plan_checkers');
    }
};
