<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMobileApp\App\Http\Controllers\AuthController;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobileNotification;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Modules\ClientMobileApp\App\Models\RegistrationOtp;
use Modules\ClientMobileApp\App\Services\MemberAccess;
use Tests\TestCase;

class MobileAdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.mysql' => config('database.connections.sqlite')]);
        DB::purge('mysql');

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('slug');
        });
        Schema::create('user_role', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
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
        Schema::connection('mysql')->create('mobile_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('contact_number', 11)->nullable();
            $table->string('password');
            $table->string('device_name')->nullable();
            $table->string('member_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->unsignedInteger('terms_version')->nullable();
            $table->unsignedInteger('privacy_version')->nullable();
            $table->timestamp('legal_accepted_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::connection('mysql')->create('mobile_configuration', function (Blueprint $table) {
            $table->id();
            $table->string('config_key')->unique();
            $table->text('config_value');
            $table->string('api_header')->nullable();
            $table->text('api_key')->nullable();
            $table->string('api_url')->nullable();
            $table->timestamps();
        });
        Schema::connection('mysql')->create('registration_otps', function (Blueprint $table) {
            $table->id();
            $table->string('email')->index();
            $table->string('name');
            $table->string('otp', 6);
            $table->timestamp('expires_at');
            $table->integer('attempts')->default(0);
            $table->boolean('verified')->default(false);
            $table->string('reset_token_hash', 64)->nullable();
            $table->timestamps();
        });
        Schema::connection('mysql')->create('mobile_legal_documents', function (Blueprint $table) {
            $table->id();
            $table->string('document_key')->unique();
            $table->string('title');
            $table->longText('html_content');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        DB::connection('mysql')->table('mobile_legal_documents')->insert([
            ['document_key' => 'terms', 'title' => 'Terms of Service', 'html_content' => '<p>Terms</p>', 'version' => 1, 'is_active' => true],
            ['document_key' => 'privacy', 'title' => 'Privacy Policy', 'html_content' => '<p>Privacy</p>', 'version' => 1, 'is_active' => true],
        ]);
        $migration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_11_24_000000_create_mobile_popups_tables.php');
        $migration->up();
        $titleMigration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_11_25_000000_add_title_to_mobile_popup_messages_table.php');
        $titleMigration->up();
        $frequencyMigration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_03_000000_add_mobile_popup_frequency_and_receipts.php');
        $frequencyMigration->up();
        $termsMigration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_03_000001_add_terms_of_use_acceptance_to_mobile_users.php');
        $termsMigration->up();
        (require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_07_000000_create_mobile_notifications_tables.php'))->up();
        (require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_08_000000_add_send_notification_to_mobile_popups.php'))->up();
    }

    private function loginAs(string $role = 'admin', bool $active = true): void
    {
        $roleId = DB::table('roles')->insertGetId(['slug' => $role]);
        DB::table('user_role')->insert(['user_id' => 1, 'role_id' => $roleId]);
        $user = new User;
        $user->forceFill(['id' => 1, 'is_active' => $active]);
        $this->actingAs($user, 'sanctum');
    }

    public function test_first_sign_in_terms_require_explicit_account_scoped_acceptance_and_remember_it(): void
    {
        $this->getJson('/api/v1/mobile/terms-of-use')->assertUnauthorized();
        $this->postJson('/api/v1/mobile/terms-of-use/accept', ['accepted' => true, 'version' => '1.0'])->assertUnauthorized();

        $first = MobileUser::create([
            'name' => 'First', 'email' => 'first@example.test', 'password' => Hash::make('Password1!'), 'is_active' => true,
            'terms_version' => 1, 'privacy_version' => 1, 'legal_accepted_at' => now(),
        ]);
        $second = MobileUser::create([
            'name' => 'Second', 'email' => 'second@example.test', 'password' => Hash::make('Password1!'), 'is_active' => true,
        ]);
        $this->actingAs($first, 'mobile');
        $this->getJson('/api/v1/mobile/terms-of-use')->assertOk()
            ->assertJsonPath('version', '1.0')->assertJsonPath('accepted_at', null);
        $this->postJson('/api/v1/mobile/terms-of-use/accept', ['accepted' => false, 'version' => '1.0'])
            ->assertUnprocessable()->assertJsonValidationErrors('accepted');
        $this->postJson('/api/v1/mobile/terms-of-use/accept', ['accepted' => true, 'version' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertNull($first->fresh()->terms_of_use_accepted_at);

        $accepted = $this->postJson('/api/v1/mobile/terms-of-use/accept', ['accepted' => true, 'version' => '1.0'])
            ->assertOk()->json('accepted_at');
        $this->assertNotNull($accepted);
        $this->assertSame('1.0', $first->fresh()->terms_of_use_version);
        $this->travel(1)->hours();
        $this->postJson('/api/v1/mobile/terms-of-use/accept', ['accepted' => true, 'version' => '1.0'])
            ->assertOk()->assertJsonPath('accepted_at', $accepted);
        $this->actingAs($first->fresh(), 'mobile');
        $this->getJson('/api/v1/mobile/terms-of-use')->assertJsonPath('accepted_at', $accepted);

        $this->actingAs($second, 'mobile');
        $this->getJson('/api/v1/mobile/terms-of-use')->assertOk()->assertJsonPath('accepted_at', null);
        $this->assertNull($second->fresh()->terms_of_use_accepted_at);
        $this->travelBack();
    }

    public function test_admin_routes_reject_unauthenticated_non_admin_and_inactive_users(): void
    {
        $this->getJson('/api/v1/mobile-admin/apis')->assertUnauthorized();
        $this->loginAs('admin-se');
        $this->getJson('/api/v1/mobile-admin/apis')->assertForbidden();
        DB::table('user_role')->delete();
        $this->loginAs('admin', false);
        $this->getJson('/api/v1/mobile-admin/apis')->assertForbidden();
    }

    public function test_popup_crud_preserves_message_ids_and_rejects_foreign_messages(): void
    {
        $this->loginAs();
        $payload = [
            'title' => 'Welcome', 'is_active' => true, 'show_decline_button' => false,
            'sort_order' => 1, 'messages' => [['html_content' => '<p>Hello</p>', 'sort_order' => 0]],
        ];
        $created = $this->postJson('/api/v1/mobile-admin/popups', $payload)->assertCreated();
        $id = $created->json('data.id');
        $created->assertJsonPath('data.display_frequency', 'every_open');
        $payload['display_frequency'] = 'once';
        $messageId = $created->json('data.messages.0.id');
        $payload['messages'][0]['id'] = $messageId;
        $payload['messages'][0]['html_content'] = '<p>Updated</p>';
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $payload)
            ->assertOk()->assertJsonPath('data.messages.0.id', $messageId)
            ->assertJsonPath('data.display_frequency', 'once');
        $invalidFrequency = array_replace($payload, ['display_frequency' => 'invalid']);
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $invalidFrequency)
            ->assertUnprocessable()->assertJsonValidationErrors('display_frequency');
        $this->getJson('/api/v1/mobile/popups')->assertJsonPath('popups.0.messages.0.html_content', '<p>Updated</p>');
        $other = MobilePopup::create(['title' => 'Other']);
        $foreign = $other->messages()->create(['html_content' => 'Other']);
        $payload['messages'][0]['id'] = $foreign->id;
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $payload)->assertUnprocessable();
        $this->assertSame('Other', $foreign->fresh()->html_content);
        $this->deleteJson("/api/v1/mobile-admin/popups/{$id}")->assertOk();
        $this->getJson('/api/v1/mobile/popups')->assertJsonCount(0, 'popups');
        unset($payload['messages'][0]['id']);
        $payload['ends_at'] = now()->addDay()->toIso8601String();
        $this->postJson('/api/v1/mobile-admin/popups', $payload)->assertCreated();
        $payload['starts_at'] = now()->addDays(2)->toIso8601String();
        $this->postJson('/api/v1/mobile-admin/popups', $payload)->assertUnprocessable();
    }

    public function test_popup_push_preference_is_stored_and_announces_only_once(): void
    {
        $this->loginAs();
        $payload = [
            'title' => 'Quiet popup', 'is_active' => true, 'show_decline_button' => false,
            'sort_order' => 0, 'send_notification' => false,
            'messages' => [['html_content' => '<p>Hello</p>', 'sort_order' => 0]],
        ];
        $created = $this->postJson('/api/v1/mobile-admin/popups', $payload)->assertCreated();
        $created->assertJsonPath('data.send_notification', false)->assertJsonPath('data.notified_at', null);
        $this->assertSame(0, MobileNotification::count());

        $id = $created->json('data.id');
        $payload['messages'][0]['id'] = $created->json('data.messages.0.id');
        $payload['send_notification'] = true;
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $payload)
            ->assertOk()->assertJsonPath('data.send_notification', true);
        $this->assertSame(1, MobileNotification::where('type', 'announcement')->count());
        $this->assertNotNull(MobilePopup::find($id)->notified_at);

        // The ticked preference survives later saves without re-sending the push.
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $payload)
            ->assertOk()->assertJsonPath('data.send_notification', true);
        $this->assertSame(1, MobileNotification::where('type', 'announcement')->count());
    }

    public function test_configuration_hides_keys_preserves_existing_key_and_validates_third_party(): void
    {
        $this->loginAs();
        DB::connection('mysql')->table('mobile_configuration')->insert([
            'config_key' => 'loa_request_backend', 'config_value' => 'system', 'api_key' => 'existing-secret',
        ]);
        $this->getJson('/api/v1/mobile-admin/configuration')->assertOk()->assertJsonMissing(['api_key' => 'existing-secret'])->assertJsonPath('has_api_key', true);
        $this->putJson('/api/v1/mobile-admin/configuration', ['config_value' => 'third_party', 'api_header' => 'X-KEY', 'api_url' => 'https://example.test'])
            ->assertOk()->assertJsonPath('has_api_key', true);
        $this->assertSame('existing-secret', DB::connection('mysql')->table('mobile_configuration')->value('api_key'));
        $this->putJson('/api/v1/mobile-admin/configuration', ['config_value' => 'third_party', 'api_header' => 'X-KEY', 'api_url' => 'https://example.test', 'api_key' => null])->assertUnprocessable();
        $this->putJson('/api/v1/mobile-admin/configuration', ['config_value' => 'third_party', 'api_header' => 'X-KEY', 'api_url' => 'ftp://example.test'])->assertUnprocessable();
    }

    public function test_legal_documents_are_public_and_editable_by_mobile_administration(): void
    {
        $this->getJson('/api/v1/mobile/legal-documents')
            ->assertOk()
            ->assertJsonPath('documents.terms.title', 'Terms of Service')
            ->assertJsonPath('documents.privacy.version', 1);

        $this->loginAs();
        $this->getJson('/api/v1/mobile-admin/legal-documents')->assertOk()->assertJsonCount(2, 'data');
        $this->putJson('/api/v1/mobile-admin/legal-documents/terms', [
            'title' => 'Updated Terms',
            'html_content' => '<p>Updated wording</p>',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('data.title', 'Updated Terms')
            ->assertJsonPath('data.version', 2);

        $this->getJson('/api/v1/mobile/legal-documents')
            ->assertJsonPath('documents.terms.html_content', '<p>Updated wording</p>')
            ->assertJsonPath('documents.terms.version', 2);

        $this->putJson('/api/v1/mobile-admin/legal-documents/privacy', [
            'title' => 'Privacy',
            'html_content' => '<p>Private</p>',
            'is_active' => false,
        ])->assertOk();
        $this->getJson('/api/v1/mobile/legal-documents')->assertJsonMissingPath('documents.privacy');
    }

    public function test_message_titles_are_saved_as_overrides_and_blank_titles_follow_the_popup_title(): void
    {
        $this->loginAs();
        $payload = [
            'title' => 'Welcome', 'is_active' => true, 'show_decline_button' => false, 'sort_order' => 0,
            'messages' => [
                ['title' => '', 'html_content' => '<p><strong>Hello</strong></p>', 'sort_order' => 0],
                ['title' => 'Details', 'html_content' => '<p>More</p>', 'sort_order' => 1],
            ],
        ];
        $created = $this->postJson('/api/v1/mobile-admin/popups', $payload)
            ->assertCreated()->assertJsonPath('data.messages.0.title', null)
            ->assertJsonPath('data.messages.1.title', 'Details');
        $id = $created->json('data.id');
        $payload['title'] = 'New welcome';
        $payload['messages'][0]['id'] = $created->json('data.messages.0.id');
        $payload['messages'][1]['id'] = $created->json('data.messages.1.id');
        $payload['messages'][1]['title'] = '';
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $payload)->assertOk()
            ->assertJsonPath('data.messages.1.title', null);
        $this->getJson('/api/v1/mobile/popups')->assertOk()
            ->assertJsonPath('popups.0.messages.0.title', 'New welcome')
            ->assertJsonPath('popups.0.messages.0.html_content', '<p><strong>Hello</strong></p>')
            ->assertJsonPath('popups.0.messages.1.title', 'New welcome');
        $payload['messages'][1]['title'] = str_repeat('a', 256);
        $this->putJson("/api/v1/mobile-admin/popups/{$id}", $payload)->assertUnprocessable();
    }

    public function test_users_can_be_searched_updated_deactivated_revoked_and_deleted(): void
    {
        $this->loginAs();
        $mobile = MobileUser::create(['name' => 'Mobile User', 'email' => 'mobile@example.test', 'password' => 'hash', 'is_active' => true, 'email_verified_at' => now()]);
        $mobile->createToken('phone');
        $this->getJson('/api/v1/mobile-admin/users?search=mobile')->assertOk()->assertJsonCount(1, 'data');
        $this->putJson("/api/v1/mobile-admin/users/{$mobile->id}", [
            'name' => 'Updated', 'email' => 'updated@example.test', 'contact_number' => '09123456789', 'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertNull($mobile->fresh()->email_verified_at);
        $this->assertSame(0, $mobile->tokens()->count());
        $mobile->createToken('another-phone');
        $this->postJson("/api/v1/mobile-admin/users/{$mobile->id}/revoke")->assertOk();
        $this->assertSame(0, $mobile->tokens()->count());
        $mobile->createToken('third-phone');
        $this->deleteJson("/api/v1/mobile-admin/users/{$mobile->id}")->assertOk();
        $this->assertSame(0, $mobile->tokens()->count());
        $this->assertNull($mobile->fresh());
    }

    public function test_admin_can_filter_and_revoke_member_activations_in_bulk(): void
    {
        $this->loginAs();
        $activated = MobileUser::create([
            'name' => 'Activated User',
            'email' => 'activated@example.test',
            'password' => 'hash',
            'member_id' => 'MEM-001',
            'is_active' => true,
        ]);
        $notActivated = MobileUser::create([
            'name' => 'Not Activated User',
            'email' => 'not-activated@example.test',
            'password' => 'hash',
            'member_id' => null,
            'is_active' => true,
        ]);
        $activated->createToken('phone');

        $this->getJson('/api/v1/mobile-admin/users?activation=activated')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activated->id);
        $this->getJson('/api/v1/mobile-admin/users?activation=not_activated')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $notActivated->id);

        $this->postJson('/api/v1/mobile-admin/users/revoke-activations', [
            'user_ids' => [$activated->id, $notActivated->id],
        ])->assertOk()->assertJsonPath('revoked', 1);

        $this->assertNull($activated->fresh()->member_id);
        $this->assertSame(0, $activated->tokens()->count());
        $this->assertNull($notActivated->fresh()->member_id);
        $request = Request::create('/api/v1/mobile/member');
        $request->setUserResolver(fn () => $activated->fresh());
        $this->assertNull(MemberAccess::resolve($request));
    }

    public function test_admin_can_send_a_personal_notification_without_broadcasting_it(): void
    {
        $this->loginAs();
        $recipient = MobileUser::create(['name' => 'Recipient', 'email' => 'recipient@example.test', 'password' => 'hash', 'is_active' => true]);
        $other = MobileUser::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'hash', 'is_active' => true]);
        $inactive = MobileUser::create(['name' => 'Inactive', 'email' => 'inactive@example.test', 'password' => 'hash', 'is_active' => false]);
        $payload = ['title' => 'Hello', 'body' => 'Private update', 'route' => '/main/profile', 'user_id' => $recipient->id];

        $this->postJson('/api/v1/mobile-admin/notifications', $payload)
            ->assertCreated()->assertJsonPath('data.mobile_user_id', $recipient->id);
        $this->assertSame(1, MobileNotification::visibleTo($recipient)->where('title', 'Hello')->count());
        $this->assertSame(0, MobileNotification::visibleTo($other)->where('title', 'Hello')->count());
        $this->getJson('/api/v1/mobile-admin/notifications')->assertOk()
            ->assertJsonPath('data.0.user.email', 'recipient@example.test');

        foreach ([null, 99999, $inactive->id] as $invalidId) {
            $this->postJson('/api/v1/mobile-admin/notifications', [...$payload, 'user_id' => $invalidId])->assertUnprocessable();
        }
        $this->postJson('/api/v1/mobile-admin/notifications', [...$payload, 'platform' => 'ios'])->assertUnprocessable();
        $this->assertSame(1, MobileNotification::count());

        $this->postJson('/api/v1/mobile-admin/notifications', [
            'title' => 'Broadcast', 'body' => 'Everyone', 'platform' => 'ios',
        ])->assertCreated()->assertJsonPath('data.mobile_user_id', null);
    }

    public function test_admin_can_delete_history_notifications_from_all_recipients_inboxes(): void
    {
        $recipient = MobileUser::create(['name' => 'Recipient', 'email' => 'recipient@example.test', 'password' => 'hash', 'is_active' => true]);
        $other = MobileUser::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'hash', 'is_active' => true]);
        $broadcast = MobileNotification::create(['type' => 'general', 'title' => 'Broadcast', 'body' => 'Everyone']);
        $personal = MobileNotification::create(['mobile_user_id' => $recipient->id, 'type' => 'admin_message', 'title' => 'Personal', 'body' => 'Private']);
        $system = MobileNotification::create(['mobile_user_id' => $recipient->id, 'type' => 'account', 'title' => 'Account', 'body' => 'Account update']);

        $this->deleteJson("/api/v1/mobile-admin/notifications/{$broadcast->id}")->assertUnauthorized();
        $this->loginAs('admin-se');
        $this->deleteJson("/api/v1/mobile-admin/notifications/{$broadcast->id}")->assertForbidden();
        DB::table('user_role')->delete();
        $this->loginAs();
        $admin = auth('sanctum')->user();
        $this->deleteJson("/api/v1/mobile-admin/notifications/{$system->id}")->assertNotFound();

        $this->actingAs($recipient, 'mobile')->postJson("/api/v1/mobile/notifications/{$personal->id}/read")->assertOk();
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/mobile-admin/notifications/{$broadcast->id}")->assertOk();
        $this->deleteJson("/api/v1/mobile-admin/notifications/{$personal->id}")->assertOk();
        $this->deleteJson("/api/v1/mobile-admin/notifications/{$personal->id}")->assertNotFound();
        $this->getJson('/api/v1/mobile-admin/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, DB::connection('mysql')->table('mobile_notification_reads')->where('mobile_notification_id', $personal->id)->count());

        $this->actingAs($recipient, 'mobile')->getJson('/api/v1/mobile/notifications')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Account')->assertJsonPath('unread_count', 1);
        $this->actingAs($other, 'mobile')->getJson('/api/v1/mobile/notifications')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('unread_count', 0);
    }

    public function test_api_catalog_includes_public_and_protected_mobile_routes(): void
    {
        $this->loginAs();
        $response = $this->getJson('/api/v1/mobile-admin/apis')->assertOk();
        $response->assertJsonFragment(['path' => '/api/v1/mobile/popups', 'authentication' => 'Public']);
        $response->assertJsonFragment(['path' => '/api/v1/mobile/me', 'authentication' => 'Mobile user']);
        $response->assertJsonFragment(['path' => '/api/v1/mobile/account', 'authentication' => 'Mobile user']);
    }

    public function test_mobile_user_must_confirm_before_account_is_permanently_deleted(): void
    {
        $mobile = MobileUser::create([
            'name' => 'Mobile User',
            'email' => 'delete@example.test',
            'password' => 'hash',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $mobile->createToken('phone');
        $this->actingAs($mobile, 'mobile');

        $this->deleteJson('/api/v1/mobile/account', ['confirmation' => 'delete'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation');
        $this->assertNotNull($mobile->fresh());
        $this->assertSame(1, $mobile->tokens()->count());

        $this->deleteJson('/api/v1/mobile/account', ['confirmation' => 'delete-account'])
            ->assertOk()
            ->assertJsonPath('message', 'Account deleted successfully.');
        $this->assertNull($mobile->fresh());
        $this->assertSame(0, DB::connection('mysql')->table('personal_access_tokens')->count());
    }

    public function test_mobile_password_reset_requires_otp_and_consumes_all_sessions(): void
    {
        $this->app->bind(AuthController::class, fn () => new class extends AuthController
        {
            protected function sendPasswordResetOtpEmail(MobileUser $user, string $otp): void {}
        });

        $mobile = MobileUser::create([
            'name' => 'Reset User',
            'email' => 'reset@example.test',
            'password' => Hash::make('old-password'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $mobile->createToken('phone');
        $mobile->createToken('tablet');

        $this->postJson('/api/v1/mobile/forgot-password', ['email' => 'unknown@example.test'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account matches that email, a reset code has been sent.');

        $this->postJson('/api/v1/mobile/forgot-password', ['email' => 'reset@example.test'])
            ->assertOk();
        $record = DB::connection('mysql')->table('registration_otps')->where('email', 'reset@example.test')->first();
        $this->assertNotNull($record);

        $this->postJson('/api/v1/mobile/forgot-password/verify', [
            'email' => 'reset@example.test',
            'otp' => '000000',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');

        $verified = $this->postJson('/api/v1/mobile/forgot-password/verify', [
            'email' => 'reset@example.test',
            'otp' => $record->otp,
        ])->assertOk();

        $this->postJson('/api/v1/mobile/reset-password', [
            'email' => 'reset@example.test',
            'token' => str_repeat('0', 64),
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('token');

        $this->postJson('/api/v1/mobile/reset-password', [
            'email' => 'reset@example.test',
            'token' => $verified->json('reset_token'),
            'password' => 'new-password',
            'password_confirmation' => 'different-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('password_confirmation');

        $this->postJson('/api/v1/mobile/reset-password', [
            'email' => 'reset@example.test',
            'token' => $verified->json('reset_token'),
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password', $mobile->fresh()->password));
        $this->assertSame(0, $mobile->tokens()->count());
        $this->assertDatabaseMissing('registration_otps', ['email' => 'reset@example.test'], 'mysql');
    }

    public function test_registration_records_the_accepted_legal_versions(): void
    {
        RegistrationOtp::create([
            'email' => 'legal@example.test',
            'name' => 'Legal Member',
            'otp' => '123456',
            'expires_at' => now()->addMinutes(10),
            'attempts' => 1,
            'verified' => true,
        ]);

        $payload = [
            'firstName' => 'Legal',
            'lastName' => 'Member',
            'email' => 'legal@example.test',
            'password' => 'StrongPassword1!',
            'passwordConfirmation' => 'StrongPassword1!',
            'deviceName' => 'Test phone',
            'agreeToTerms' => true,
            'terms_version' => 1,
            'privacy_version' => 1,
        ];

        $this->postJson('/api/v1/mobile/register', $payload)
            ->assertCreated()
            ->assertJsonPath('user.email', 'legal@example.test');

        $user = MobileUser::where('email', 'legal@example.test')->firstOrFail();
        $this->assertSame(1, $user->terms_version);
        $this->assertSame(1, $user->privacy_version);
        $this->assertNotNull($user->legal_accepted_at);

        RegistrationOtp::create([
            'email' => 'stale@example.test',
            'name' => 'Stale Member',
            'otp' => '654321',
            'expires_at' => now()->addMinutes(10),
            'attempts' => 1,
            'verified' => true,
        ]);
        $payload['email'] = 'stale@example.test';
        $payload['terms_version'] = 99;
        $this->postJson('/api/v1/mobile/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('agreeToTerms');
    }
}
