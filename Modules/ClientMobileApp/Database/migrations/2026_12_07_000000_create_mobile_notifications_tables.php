<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->create('mobile_device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mobile_user_id')->constrained('mobile_users')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->string('platform', 10);
            $table->string('app_version', 20)->nullable();
            $table->string('device_name')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['mobile_user_id', 'platform']);
        });

        Schema::connection('mysql')->create('mobile_notifications', function (Blueprint $table) {
            $table->id();
            // NULL = broadcast to every mobile user (optionally limited to one platform).
            $table->foreignId('mobile_user_id')->nullable()->constrained('mobile_users')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('title', 160);
            $table->text('body');
            $table->json('data')->nullable();
            $table->string('platform', 10)->nullable();
            $table->unsignedInteger('push_sent')->default(0);
            $table->unsignedInteger('push_failed')->default(0);
            $table->timestamps();

            $table->index(['mobile_user_id', 'id']);
        });

        Schema::connection('mysql')->create('mobile_notification_reads', function (Blueprint $table) {
            $table->foreignId('mobile_notification_id')->constrained('mobile_notifications')->cascadeOnDelete();
            $table->foreignId('mobile_user_id')->constrained('mobile_users')->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->primary(['mobile_notification_id', 'mobile_user_id']);
        });

        Schema::connection('mysql')->create('mobile_app_versions', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 10)->unique();
            $table->string('latest_version', 20);
            $table->string('min_supported_version', 20)->nullable();
            $table->string('store_url', 2048)->nullable();
            $table->text('release_notes')->nullable();
            $table->timestamps();
        });

        Schema::connection('mysql')->create('mobile_loa_status_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('portal_request_id')->primary();
            $table->string('member_id', 20)->index();
            $table->string('loa_status', 40)->nullable();
            $table->timestamps();
        });

        Schema::connection('mysql')->table('mobile_popups', function (Blueprint $table) {
            $table->timestamp('notified_at')->nullable();
        });
        // Popups published before push support existed must not be re-announced.
        DB::connection('mysql')->table('mobile_popups')->update(['notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::connection('mysql')->table('mobile_popups', function (Blueprint $table) {
            $table->dropColumn('notified_at');
        });
        Schema::connection('mysql')->dropIfExists('mobile_loa_status_snapshots');
        Schema::connection('mysql')->dropIfExists('mobile_app_versions');
        Schema::connection('mysql')->dropIfExists('mobile_notification_reads');
        Schema::connection('mysql')->dropIfExists('mobile_notifications');
        Schema::connection('mysql')->dropIfExists('mobile_device_tokens');
    }
};
