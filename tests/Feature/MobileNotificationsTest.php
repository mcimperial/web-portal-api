<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMobileApp\App\Models\MobileAppVersion;
use Modules\ClientMobileApp\App\Models\MobileDeviceToken;
use Modules\ClientMobileApp\App\Models\MobileNotification;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Modules\ClientMobileApp\App\Services\MobileNotifier;
use Modules\ClientMobileApp\App\Services\MobilePushService;
use Tests\TestCase;

class MobileNotificationsTest extends TestCase
{
    private const ANDROID_TOKEN = 'android-device-token-aaaaaaaaaaaaaaaaaaaa';

    private const IOS_TOKEN = 'f1e2d3c4b5a69788f1e2d3c4b5a69788f1e2d3c4b5a69788f1e2d3c4b5a69788';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['mysql', 'mysql_masterlist'] as $connection) {
            config(["database.connections.{$connection}" => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ]]);
            DB::purge($connection);
        }
        config(['database.default' => 'mysql']);
        Http::preventStrayRequests();

        Schema::connection('mysql')->create('mobile_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid');
            $table->string('name');
            $table->string('email');
            $table->string('password')->nullable();
            $table->string('member_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::connection('mysql')->create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        foreach ([
            '2026_11_22_000001_create_mobile_loa_request_details_table.php',
            '2026_11_24_000000_create_mobile_popups_tables.php',
            '2026_11_25_000000_add_title_to_mobile_popup_messages_table.php',
            '2026_12_03_000000_add_mobile_popup_frequency_and_receipts.php',
            '2026_12_07_000000_create_mobile_notifications_tables.php',
            '2026_12_08_000000_add_send_notification_to_mobile_popups.php',
        ] as $file) {
            (require base_path("Modules/ClientMobileApp/Database/migrations/{$file}"))->up();
        }
        Schema::connection('mysql_masterlist')->create('app_portal_requests', function (Blueprint $table) {
            $table->id();
            $table->string('member_id');
            $table->string('provider')->nullable();
            $table->string('loa_status')->nullable();
            $table->string('loa_number')->nullable();
            $table->timestamps();
        });
    }

    private function user(string $email, ?string $memberId = null): MobileUser
    {
        return MobileUser::create(['name' => 'Member', 'email' => $email, 'member_id' => $memberId, 'is_active' => true]);
    }

    private function configurePushProviders(): void
    {
        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($rsa, $rsaPem);
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($ec, $ecPem);

        config([
            'services.fcm.credentials' => json_encode([
                'project_id' => 'llibi-test', 'client_email' => 'push@llibi-test.iam.gserviceaccount.com',
                'private_key' => $rsaPem, 'token_uri' => 'https://oauth2.googleapis.com/token',
            ]),
            'services.apns' => [
                'key_id' => 'KEY123', 'team_id' => 'TEAM123', 'bundle_id' => 'app.llibi.mobile',
                'private_key' => $ecPem, 'production' => false,
            ],
        ]);
    }

    public function test_device_tokens_follow_the_signed_in_account_and_can_be_unregistered(): void
    {
        $first = $this->user('first@example.test');
        $second = $this->user('second@example.test');
        $payload = ['token' => self::ANDROID_TOKEN, 'platform' => 'android', 'app_version' => '1.0.0'];

        $this->postJson('/api/v1/mobile/notifications/register-device', $payload)->assertUnauthorized();
        $this->actingAs($first, 'mobile')->postJson('/api/v1/mobile/notifications/register-device', $payload)->assertOk();
        $this->actingAs($second, 'mobile')->postJson('/api/v1/mobile/notifications/register-device', $payload)->assertOk();
        $this->assertSame([$second->id], MobileDeviceToken::pluck('mobile_user_id')->all());

        // Another account cannot remove a token it does not own.
        $this->actingAs($first, 'mobile')->postJson('/api/v1/mobile/notifications/unregister-device', ['token' => self::ANDROID_TOKEN])->assertOk();
        $this->assertSame(1, MobileDeviceToken::count());
        $this->actingAs($second, 'mobile')->postJson('/api/v1/mobile/notifications/unregister-device', ['token' => self::ANDROID_TOKEN])->assertOk();
        $this->assertSame(0, MobileDeviceToken::count());
    }

    public function test_inbox_combines_personal_and_broadcast_notifications_with_read_state(): void
    {
        $old = MobileNotification::create(['type' => 'general', 'title' => 'Before signup', 'body' => 'Old']);
        $old->forceFill(['created_at' => now()->subDays(5)])->save();
        $user = $this->user('member@example.test');
        $other = $this->user('other@example.test');
        $notifier = app(MobileNotifier::class);
        $notifier->broadcast('announcement', 'Everyone', 'Hello all');
        $notifier->broadcast('app_update', 'iOS only', 'Update', [], 'ios');
        $mine = $notifier->notifyUser($user, 'account', 'Password changed', 'Changed');
        $notifier->notifyUser($other, 'account', 'Not mine', 'Private');

        $this->actingAs($user, 'mobile');
        $this->getJson('/api/v1/mobile/notifications?platform=android')->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonPath('data.0.title', 'Password changed')
            ->assertJsonPath('data.1.title', 'Everyone')
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/mobile/notifications/unread-count?platform=ios')->assertJsonPath('unread_count', 3);

        $this->postJson("/api/v1/mobile/notifications/{$mine->id}/read", ['platform' => 'android'])->assertJsonPath('unread_count', 1);
        $this->postJson("/api/v1/mobile/notifications/{$mine->id}/read")->assertOk();
        $foreign = MobileNotification::where('title', 'Not mine')->first();
        $this->postJson("/api/v1/mobile/notifications/{$foreign->id}/read")->assertNotFound();
        $this->getJson('/api/v1/mobile/notifications?platform=android')->assertJsonPath('data.0.read_at', fn ($value) => $value !== null);

        $this->postJson('/api/v1/mobile/notifications/read-all', ['platform' => 'ios'])->assertJsonPath('unread_count', 0);
        $this->getJson('/api/v1/mobile/notifications/unread-count?platform=ios')->assertJsonPath('unread_count', 0);
        $this->actingAs($other, 'mobile')->getJson('/api/v1/mobile/notifications/unread-count')->assertJsonPath('unread_count', 2);
    }

    public function test_deleted_notifications_are_not_pushed_by_deferred_delivery(): void
    {
        $user = $this->user('member@example.test');
        MobileDeviceToken::create(['mobile_user_id' => $user->id, 'token_hash' => MobileDeviceToken::hashToken(self::ANDROID_TOKEN), 'token' => self::ANDROID_TOKEN, 'platform' => 'android']);
        $push = \Mockery::mock(MobilePushService::class);
        $push->shouldNotReceive('send');
        $notifier = new MobileNotifier($push);
        $console = new \ReflectionProperty(app(), 'isRunningInConsole');
        $original = $console->getValue(app());
        $console->setValue(app(), false);
        try {
            $personal = $notifier->notifyUser($user, 'admin_message', 'Personal', 'Private');
            $broadcast = $notifier->broadcast('general', 'Broadcast', 'Everyone');
            $personal->delete();
            $broadcast->delete();
            app()->terminate();
        } finally {
            $console->setValue(app(), $original);
        }
    }

    public function test_pushes_are_sent_through_fcm_and_apns_and_invalid_tokens_are_pruned(): void
    {
        $this->configurePushProviders();
        $user = $this->user('member@example.test');
        $android = MobileDeviceToken::create(['mobile_user_id' => $user->id, 'token_hash' => MobileDeviceToken::hashToken(self::ANDROID_TOKEN), 'token' => self::ANDROID_TOKEN, 'platform' => 'android']);
        $ios = MobileDeviceToken::create(['mobile_user_id' => $user->id, 'token_hash' => MobileDeviceToken::hashToken(self::IOS_TOKEN), 'token' => self::IOS_TOKEN, 'platform' => 'ios']);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'google-access-token']),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/llibi-test/messages/1']),
            'api.sandbox.push.apple.com/*' => Http::response(['reason' => 'BadDeviceToken'], 400),
        ]);

        $notification = app(MobileNotifier::class)->notifyUser($user, 'loa_status', 'LOA approved', 'Approved', ['route' => '/main/active-claims']);

        Http::assertSent(function (ClientRequest $request) use ($notification) {
            return $request->url() === 'https://fcm.googleapis.com/v1/projects/llibi-test/messages:send'
                && $request->hasHeader('Authorization', 'Bearer google-access-token')
                && $request['message']['token'] === self::ANDROID_TOKEN
                && $request['message']['data']['route'] === '/main/active-claims'
                && $request['message']['data']['notification_id'] === (string) $notification->id
                && $request['message']['android']['notification']['notification_count'] === 1;
        });
        Http::assertSent(function (ClientRequest $request) {
            if (! str_starts_with($request->url(), 'https://api.sandbox.push.apple.com/3/device/')) {
                return false;
            }
            $signature = explode('.', substr($request->header('authorization')[0], 7))[2];

            return $request->hasHeader('apns-topic', 'app.llibi.mobile')
                && $request['aps']['alert']['title'] === 'LOA approved'
                && $request['aps']['badge'] === 1
                && strlen(base64_decode(strtr($signature, '-_', '+/'))) === 64;
        });
        $this->assertNotNull($android->fresh());
        $this->assertNull($ios->fresh());
        $this->assertSame([1, 1], [$notification->fresh()->push_sent, $notification->fresh()->push_failed]);
    }

    public function test_app_version_is_public_per_platform(): void
    {
        $this->getJson('/api/v1/mobile/app-version?platform=android')->assertOk()->assertJsonPath('data', null);
        MobileAppVersion::create(['platform' => 'android', 'latest_version' => '1.2.0', 'min_supported_version' => '1.0.0', 'store_url' => 'https://play.google.com/store/apps/details?id=app.llibi.mobile']);
        $this->getJson('/api/v1/mobile/app-version?platform=android')->assertOk()
            ->assertJsonPath('data.latest_version', '1.2.0')
            ->assertJsonPath('data.min_supported_version', '1.0.0');
        $this->getJson('/api/v1/mobile/app-version?platform=web')->assertUnprocessable();
    }

    public function test_sync_command_announces_popups_once_and_notifies_loa_status_changes(): void
    {
        $requester = $this->user('employee@example.test', 'EMP-1');
        $patient = $this->user('spouse@example.test', 'SPOUSE-1');
        $outsider = $this->user('outsider@example.test', 'OTHER-1');
        $portal = DB::connection('mysql_masterlist')->table('app_portal_requests');
        $historical = $portal->insertGetId(['member_id' => 'EMP-1', 'provider' => 'Old Clinic', 'loa_status' => 'Approved', 'created_at' => now(), 'updated_at' => now()]);

        // First run only records a baseline: nothing historical is announced.
        $this->artisan('mobile:sync-notifications')->assertSuccessful();
        $this->assertSame(0, MobileNotification::count());

        $loa = $portal->insertGetId(['member_id' => 'EMP-1', 'provider' => 'City Hospital', 'loa_status' => 'Pending Approval', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection('mysql')->table('mobile_loa_request_details')->insert([
            'portal_request_id' => $loa, 'member_id' => 'EMP-1',
            'details' => json_encode(['patient' => ['member_id' => 'SPOUSE-1']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $popup = MobilePopup::create(['title' => 'Holiday hours', 'is_active' => true, 'starts_at' => now()->subMinute()]);
        $popup->messages()->create(['html_content' => '<p>Our offices close <b>early</b>.</p>']);

        $this->artisan('mobile:sync-notifications')->assertSuccessful();
        $this->assertSame(['announcement'], MobileNotification::pluck('type')->all());
        $this->assertSame('Our offices close early.', MobileNotification::first()->body);

        $portal->where('id', $loa)->update(['loa_status' => 'Approved', 'loa_number' => 'LOA-77', 'updated_at' => now()]);
        $portal->where('id', $historical)->update(['loa_status' => 'Approved', 'updated_at' => now()]);
        $this->artisan('mobile:sync-notifications')->assertSuccessful();
        $this->artisan('mobile:sync-notifications')->assertSuccessful();

        $statusNotifications = MobileNotification::where('type', 'loa_status')->get();
        $this->assertEqualsCanonicalizing([$requester->id, $patient->id], $statusNotifications->pluck('mobile_user_id')->all());
        $this->assertSame('LOA approved', $statusNotifications->first()->title);
        $this->assertStringContainsString('LOA-77', $statusNotifications->first()->body);
        $this->assertSame(0, MobileNotification::where('mobile_user_id', $outsider->id)->count());
        $this->assertSame(1, MobileNotification::where('type', 'announcement')->count());
    }

    public function test_signing_out_everywhere_removes_push_registrations(): void
    {
        $user = $this->user('member@example.test');
        MobileDeviceToken::create(['mobile_user_id' => $user->id, 'token_hash' => 'hash', 'token' => self::ANDROID_TOKEN, 'platform' => 'android']);

        $this->actingAs($user, 'mobile')->postJson('/api/v1/mobile/logout-all')->assertOk();

        $this->assertSame(0, MobileDeviceToken::count());
    }
}
