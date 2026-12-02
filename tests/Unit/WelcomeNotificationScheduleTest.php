<?php

namespace Tests\Unit;

use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMasterlist\App\Http\Controllers\SendNotificationController;
use Modules\ClientMasterlist\App\Models\Enrollment;
use Modules\ClientMasterlist\App\Models\Notification;
use Tests\TestCase;

class WelcomeNotificationScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('enrollment_id');
            $table->string('enrollment_status');
            $table->string('status');
            $table->boolean('with_dependents')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('principal_id');
            $table->boolean('is_renewal')->default(false);
            $table->date('certificate_date_issued')->nullable();
            $table->timestamps();
        });
        Schema::create('cm_notification_logs', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('notification_id');
            $table->unsignedInteger('principal_id');
            $table->string('status');
            $table->text('details');
            $table->dateTime('date_sent');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_daily_welcome_uses_certificate_date_and_insurance_update_window(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:30');
        $this->addEnrollee(1, '2026-12-01', '2026-12-01 09:00:01');
        $this->addEnrollee(2, '2026-12-02', '2026-12-02 08:59:59');
        $this->addEnrollee(3, '2026-12-01', '2026-12-01 09:00:00');
        $this->addEnrollee(4, '2026-11-30', '2026-12-02 08:00:00');
        $this->addEnrollee(5, '2026-12-03', '2026-12-02 08:00:00');
        $this->addEnrollee(6, null, '2026-12-02 08:00:00');
        $this->addEnrollee(7, '', '2026-12-02 08:00:00');
        $this->addEnrollee(8, '2026-12-02', '2026-12-02 09:00:31');
        $this->addEnrollee(9, '2026-12-02', '2026-12-02 08:00:00', true);
        $this->addEnrollee(10, '2026-12-02', '2026-12-02 08:00:00');
        DB::table('cm_notification_logs')->insert([
            'notification_id' => 7,
            'principal_id' => 10,
            'status' => 'SUCCESS',
            'details' => '{"enrollment_status":"APPROVED"}',
            'date_sent' => '2026-12-01 10:00:00',
        ]);

        $this->assertSame([1, 2], $this->resolve('0 9 * * *'));
    }

    public function test_weekly_welcome_uses_certificate_dates_since_previous_scheduled_run(): void
    {
        Carbon::setTestNow('2026-12-07 09:00:00');
        $this->addEnrollee(1, '2026-11-30', '2026-11-01 08:00:00');
        $this->addEnrollee(2, '2026-12-07', '2026-12-07 08:00:00');
        $this->addEnrollee(3, '2026-11-29', '2026-12-07 08:00:00');
        $this->addEnrollee(4, null, '2026-12-07 08:00:00');

        $this->assertSame([1, 2], $this->resolve('0 9 * * 1'));
    }

    public function test_daily_schedule_with_multiple_times_uses_the_previous_run(): void
    {
        Carbon::setTestNow('2026-12-02 17:00:00');
        $this->addEnrollee(1, '2026-12-02', '2026-12-02 09:00:01');
        $this->addEnrollee(2, '2026-12-02', '2026-12-02 09:00:00');
        $this->addEnrollee(3, '2026-12-01', '2026-12-02 10:00:00');

        $this->assertSame([1], $this->resolve('0 9,17 * * *'));
    }

    public function test_pending_notifications_still_use_the_enrollee_update_time(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:00');
        DB::table('cm_principal')->insert([
            'id' => 1,
            'enrollment_id' => 1,
            'enrollment_status' => 'PENDING',
            'status' => 'ACTIVE',
            'with_dependents' => true,
            'updated_at' => '2026-12-02 08:00:00',
        ]);
        $notification = $this->notification('0 9 * * *', 'ENROLLMENT START (PENDING)');
        $method = new \ReflectionMethod(SendNotificationController::class, 'getEnrolleesByStatus');
        $method->setAccessible(true);

        $this->assertSame([1], $method->invoke(new SendNotificationController(), 1, true, 'PENDING', $notification));
    }

    private function addEnrollee(int $id, ?string $certificateDate, string $insuranceUpdatedAt, bool $isRenewal = false): void
    {
        DB::table('cm_principal')->insert([
            'id' => $id,
            'enrollment_id' => 1,
            'enrollment_status' => 'APPROVED',
            'status' => 'ACTIVE',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        DB::table('cm_health_insurance')->insert([
            'principal_id' => $id,
            'certificate_date_issued' => $certificateDate,
            'is_renewal' => $isRenewal,
            'updated_at' => $insuranceUpdatedAt,
        ]);
    }

    private function resolve(string $schedule): array
    {
        $notification = $this->notification($schedule, 'APPROVED BY HMO (WELCOME EMAIL)');
        $method = new \ReflectionMethod(SendNotificationController::class, 'checkNotificationStatus');
        $method->setAccessible(true);

        return $method->invoke(new SendNotificationController(), $notification->notification_type, 1, $notification);
    }

    private function notification(string $schedule, string $type): Notification
    {
        $company = new Company();
        $company->company_code = 'TEST';
        $enrollment = new Enrollment();
        $enrollment->setRelation('company', $company);
        $enrollment->setRelation('insuranceProvider', null);
        $notification = new Notification([
            'notification_type' => $type,
            'schedule' => $schedule,
        ]);
        $notification->id = 7;
        $notification->setRelation('enrollment', $enrollment);

        return $notification;
    }
}
