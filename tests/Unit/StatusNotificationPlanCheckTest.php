<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMasterlist\App\Http\Controllers\SendNotificationController;
use Modules\ClientMasterlist\App\Models\Notification;
use Tests\TestCase;

class StatusNotificationPlanCheckTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_notification', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->string('notification_type')->nullable();
            $table->string('plan_check')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->string('enrollment_status');
            $table->string('email1')->nullable();
            $table->string('email2')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('principal_id');
            $table->string('plan')->nullable();
        });
        DB::table('cm_enrollment')->insert(['id' => 1]);
        DB::table('cm_notification')->insert([
            'id' => 1, 'enrollment_id' => 1, 'notification_type' => 'TEST', 'plan_check' => 'GOLD',
        ]);
        DB::table('cm_principal')->insert([
            ['id' => 1, 'enrollment_id' => 1, 'enrollment_status' => 'PENDING'],
            ['id' => 2, 'enrollment_id' => 1, 'enrollment_status' => 'PENDING'],
        ]);
        DB::table('cm_health_insurance')->insert([
            ['principal_id' => 1, 'plan' => 'GOLD_P'],
            ['principal_id' => 2, 'plan' => 'SILVER_P'],
        ]);
        $migration = require base_path('Modules/ClientMasterlist/Database/migrations/2026_12_08_000000_create_enrollment_plan_checkers.php');
        $migration->up();
    }

    public function test_status_send_uses_the_explicit_checkbox_and_preserves_old_client_default(): void
    {
        $controller = new SendNotificationController();
        foreach ([
            [false, ['1', '2']],
            [true, ['1']],
            [null, ['1']],
        ] as [$choice, $expected]) {
            $data = ['notification_id' => 1, 'enrollee_status' => 'PENDING', 'to' => ''];
            if ($choice !== null) {
                $data['apply_plan_check'] = $choice;
            }
            $response = $controller->send(Request::create('/', 'POST', $data));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($expected, array_column($response->getData(true)['results'], 'enrollee_id'));
        }
    }

    public function test_manual_enrollee_selection_cannot_bypass_plan_check_with_status_option(): void
    {
        $request = Request::create('/', 'POST', [
            'notification_id' => 1, 'to' => '2', 'apply_plan_check' => false,
        ]);
        $response = (new SendNotificationController())->send($request);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('do not match', $response->getData(true)['message']);
    }

    public function test_status_without_a_configured_checker_keeps_all_matching_enrollees(): void
    {
        DB::table('cm_notification')->where('id', 1)->update(['plan_check' => 'NONE']);
        $request = Request::create('/', 'POST', [
            'notification_id' => 1, 'enrollee_status' => 'PENDING', 'apply_plan_check' => true,
        ]);
        $response = (new SendNotificationController())->send($request);
        $this->assertSame(['1', '2'], array_column($response->getData(true)['results'], 'enrollee_id'));
    }

    public function test_status_bypass_is_respected_by_nested_email_checks(): void
    {
        $notification = Notification::findOrFail(1);
        foreach (['sendToMultipleEmails', 'sendSingleEmail'] as $name) {
            $method = new \ReflectionMethod(SendNotificationController::class, $name);
            $response = $method->invoke(new SendNotificationController(), [
                'to' => 'invalid', 'enrollee_id' => 2, '_plan_check' => '',
            ], $notification);
            $this->assertSame('No valid recipient email addresses provided after filtering.', $response->getData(true)['message']);
            $response = $method->invoke(new SendNotificationController(), [
                'to' => 'invalid', 'enrollee_id' => 2, '_plan_check' => 'GOLD',
            ], $notification);
            $this->assertStringContainsString('do not match', $response->getData(true)['message']);
        }
    }
}
