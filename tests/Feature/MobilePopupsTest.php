<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Tests\TestCase;

class MobilePopupsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.mysql' => config('database.connections.sqlite')]);
        DB::purge('mysql');

        $migration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_11_24_000000_create_mobile_popups_tables.php');
        $migration->down();
        $migration->up();
        $titleMigration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_11_25_000000_add_title_to_mobile_popup_messages_table.php');
        $titleMigration->up();
        Schema::connection('mysql')->create('mobile_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid');
            $table->string('name');
            $table->string('email');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        $frequencyMigration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_03_000000_add_mobile_popup_frequency_and_receipts.php');
        $frequencyMigration->up();
        (require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_07_000000_create_mobile_notifications_tables.php'))->up();
        (require base_path('Modules/ClientMobileApp/Database/migrations/2026_12_08_000000_add_send_notification_to_mobile_popups.php'))->up();
    }

    public function test_seen_popups_remain_available_for_reopening_but_receipts_are_account_scoped(): void
    {
        $popup = MobilePopup::create(['title' => 'Once', 'is_active' => true, 'display_frequency' => 'once']);
        $popup->messages()->create(['html_content' => '<p>Notice</p>']);
        $first = MobileUser::create(['name' => 'First', 'email' => 'first@example.test', 'is_active' => true]);
        $second = MobileUser::create(['name' => 'Second', 'email' => 'second@example.test', 'is_active' => true]);

        $this->getJson('/api/v1/mobile/popups/available')->assertUnauthorized();
        $this->postJson("/api/v1/mobile/popups/{$popup->id}/seen")->assertUnauthorized();
        $this->actingAs($first, 'mobile');
        $this->getJson('/api/v1/mobile/popups/available')->assertOk()
            ->assertJsonPath('popups.0.display_frequency', 'once')
            ->assertJsonPath('popups.0.has_seen', false);
        $this->postJson("/api/v1/mobile/popups/{$popup->id}/seen")->assertOk();
        $this->postJson("/api/v1/mobile/popups/{$popup->id}/seen")->assertOk();
        $this->assertSame(1, DB::connection('mysql')->table('mobile_popup_receipts')->count());
        $this->getJson('/api/v1/mobile/popups/available')->assertOk()
            ->assertJsonCount(1, 'popups')->assertJsonPath('popups.0.has_seen', true);

        $this->actingAs($second, 'mobile');
        $this->getJson('/api/v1/mobile/popups/available')->assertOk()
            ->assertJsonPath('popups.0.has_seen', false);
        $popup->update(['is_active' => false]);
        $this->postJson("/api/v1/mobile/popups/{$popup->id}/seen")->assertNotFound();
        $this->getJson('/api/v1/mobile/popups/available')->assertJsonCount(0, 'popups');
    }

    public function test_it_returns_only_current_active_popups_in_order_with_ordered_messages(): void
    {
        $second = MobilePopup::create(['title' => 'Second', 'is_active' => true, 'sort_order' => 2]);
        $second->messages()->create(['image_url' => 'https://example.com/promo.png']);

        $first = MobilePopup::create([
            'title' => 'First',
            'is_active' => true,
            'show_decline_button' => true,
            'decline_label' => 'Decline',
            'sort_order' => 1,
        ]);
        $first->messages()->create(['title' => 'Page two', 'html_content' => '<p>Page 2</p>', 'sort_order' => 2]);
        $first->messages()->create(['html_content' => '<p>Page 1</p>', 'sort_order' => 1]);

        MobilePopup::create(['title' => 'Inactive', 'is_active' => false])
            ->messages()->create(['html_content' => '<p>Hidden</p>']);
        MobilePopup::create(['title' => 'Expired', 'is_active' => true, 'ends_at' => now()->subDay()])
            ->messages()->create(['html_content' => '<p>Old</p>']);
        MobilePopup::create(['title' => 'Empty', 'is_active' => true]);

        $response = $this->getJson('/api/v1/mobile/popups')->assertOk();

        $this->assertSame(['First', 'Second'], array_column($response->json('popups'), 'title'));
        $this->assertTrue($response->json('popups.0.show_decline_button'));
        $this->assertSame(
            ['<p>Page 1</p>', '<p>Page 2</p>'],
            array_column($response->json('popups.0.messages'), 'html_content')
        );
        $this->assertSame(['First', 'Page two'], array_column($response->json('popups.0.messages'), 'title'));
        $this->assertSame('https://example.com/promo.png', $response->json('popups.1.messages.0.image_url'));
        $this->assertSame('Second', $response->json('popups.1.messages.0.title'));

        $first->update(['title' => 'Updated popup title']);
        $this->getJson('/api/v1/mobile/popups')
            ->assertJsonPath('popups.0.messages.0.title', 'Updated popup title')
            ->assertJsonPath('popups.0.messages.1.title', 'Page two');
    }
}
