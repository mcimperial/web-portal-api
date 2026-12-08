<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\ClientMasterlist\App\Http\Controllers\NotificationController;
use Modules\ClientMasterlist\App\Http\Controllers\SendNotificationController;
use Modules\ClientMasterlist\App\Http\Controllers\EnrolleeManageDependentController;
use Modules\ClientMasterlist\App\Http\Controllers\EnrollmentController;
use Modules\ClientMasterlist\App\Http\Requests\Enrollments\UpdateEnrollmentRequest;
use Modules\ClientMasterlist\App\Models\Enrollment;
use Modules\ClientMasterlist\App\Models\Notification;
use Modules\ClientMasterlist\App\Services\Enrollments\EnrollmentPlanCheckerService;
use Modules\ClientMasterlist\App\Services\Enrollments\PlanCheckerMatcher;
use Modules\ClientMasterlist\App\Services\Enrollments\EnrollmentAccessService;
use Modules\ClientMasterlist\App\Services\Enrollments\EnrollmentPayloadService;
use Tests\TestCase;

class EnrollmentPlanCheckerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
        });
        Schema::create('cm_notification', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id')->nullable();
            $table->string('plan_check')->nullable();
            $table->softDeletes();
        });
        DB::table('cm_enrollment')->insert([['id' => 1], ['id' => 2]]);
    }

    private function migrate(): void
    {
        $migration = require base_path('Modules/ClientMasterlist/Database/migrations/2026_12_08_000000_create_enrollment_plan_checkers.php');
        $migration->up();
    }

    public function test_migration_backfills_distinct_used_rules_including_deleted_notifications(): void
    {
        DB::table('cm_notification')->insert([
            ['enrollment_id' => 1, 'plan_check' => ' competitive ', 'deleted_at' => null],
            ['enrollment_id' => 1, 'plan_check' => 'COMPETITIVE', 'deleted_at' => null],
            ['enrollment_id' => 1, 'plan_check' => 'gold', 'deleted_at' => '2026-01-01'],
            ['enrollment_id' => 1, 'plan_check' => 'NONE', 'deleted_at' => null],
            ['enrollment_id' => 1, 'plan_check' => ' ', 'deleted_at' => null],
            ['enrollment_id' => 2, 'plan_check' => 'gold', 'deleted_at' => null],
        ]);
        $this->migrate();

        $rows = DB::table('cm_enrollment_plan_checkers')->orderBy('enrollment_id')->orderBy('name')
            ->get(['enrollment_id', 'name', 'legacy_rule'])->map(fn ($row) => (array) $row)->all();
        $this->assertSame([
            ['enrollment_id' => 1, 'name' => 'COMPETITIVE', 'legacy_rule' => 'COMPETITIVE'],
            ['enrollment_id' => 1, 'name' => 'GOLD', 'legacy_rule' => 'GOLD'],
            ['enrollment_id' => 2, 'name' => 'GOLD', 'legacy_rule' => 'GOLD'],
        ], $rows);
    }

    public function test_checker_names_match_plans_and_or_blank_includes_empty_plans(): void
    {
        $matcher = new PlanCheckerMatcher();
        $this->assertFalse($matcher->matches(null, 'COMPETITIVE'));
        $this->assertTrue($matcher->matches('competitive_p', 'COMPETITIVE'));
        $this->assertFalse($matcher->matches('gold', 'COMPETITIVE'));
        $this->assertTrue($matcher->matches('group platinum plan', 'PLATINUM'));
        $this->assertTrue($matcher->matches(' family ', 'MAXICARE FAMILY COVERAGE PLAN'));
        $this->assertTrue($matcher->matches('family', 'MAXICARE FAMILY COVERAGE PLAN OR BLANK'));
        $this->assertFalse($matcher->matches('single', 'MAXICARE FAMILY COVERAGE PLAN'));
        $this->assertFalse($matcher->matches(' ', 'PLATINUM'));
        $this->assertTrue($matcher->matches(null, 'competitive or blank'));
        $this->assertTrue($matcher->matches(' ', 'COMPETITIVE OR BLANK'));
        $this->assertTrue($matcher->matches('Competitive_P', 'COMPETITIVE OR BLANK'));
        $this->assertFalse($matcher->matches('platinum', 'COMPETITIVE OR BLANK'));
        $this->assertTrue($matcher->matches('platinum_p', 'PLATINUM OR BLANK'));
        $this->assertTrue($matcher->matches('', 'PLATINUM OR BLANK'));
        $this->assertFalse($matcher->matches('anything', 'OLD RULE'));
    }

    public function test_sync_preserves_legacy_rules_and_protects_deleted_notification_references(): void
    {
        DB::table('cm_notification')->insert([
            'enrollment_id' => 1, 'plan_check' => ' competitive ', 'deleted_at' => '2026-01-01',
        ]);
        $this->migrate();
        $enrollment = Enrollment::findOrFail(1);
        $service = new EnrollmentPlanCheckerService();
        $service->sync($enrollment, ['COMPETITIVE', 'CUSTOM']);
        $this->assertSame('COMPETITIVE', $enrollment->planCheckers()->where('name', 'COMPETITIVE')->value('legacy_rule'));
        $this->assertNull($enrollment->planCheckers()->where('name', 'CUSTOM')->value('legacy_rule'));
        $service->sync($enrollment, ['COMPETITIVE']);
        $this->assertFalse($enrollment->planCheckers()->where('name', 'CUSTOM')->exists());

        $this->expectException(ValidationException::class);
        $service->sync($enrollment, []);
    }

    public function test_notification_selection_is_scoped_to_enrollment(): void
    {
        $this->migrate();
        $enrollment = Enrollment::findOrFail(1);
        (new EnrollmentPlanCheckerService())->sync($enrollment, ['CUSTOM']);
        $validate = new \ReflectionMethod(NotificationController::class, 'validatePlanCheck');
        $validate->invoke(new NotificationController(), $enrollment, ' custom ');
        $validate->invoke(new NotificationController(), $enrollment, 'NONE');

        $this->expectException(ValidationException::class);
        $validate->invoke(new NotificationController(), Enrollment::findOrFail(2), 'CUSTOM');
    }

    public function test_sync_rejects_stale_checker_lists_without_losing_new_checkers(): void
    {
        $this->migrate();
        $enrollment = Enrollment::findOrFail(1);
        $service = new EnrollmentPlanCheckerService();
        $service->sync($enrollment, ['FIRST']);
        $service->sync($enrollment, ['FIRST', 'SECOND'], ['FIRST']);

        try {
            $service->sync($enrollment, ['FIRST', 'THIRD'], ['FIRST']);
            $this->fail('A stale checker list must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('plan_checkers', $exception->errors());
        }
        $this->assertSame(['FIRST', 'SECOND'], $enrollment->planCheckers()->pluck('name')->all());
    }

    public function test_notification_filter_resolves_configuration_and_fails_closed(): void
    {
        $this->migrate();
        $enrollment = Enrollment::findOrFail(1);
        (new EnrollmentPlanCheckerService())->sync($enrollment, ['CUSTOM', 'CUSTOM OR BLANK']);
        $notification = new Notification(['plan_check' => ' custom ']);
        $notification->setRelation('enrollment', $enrollment);
        $enrollees = collect([
            (object) ['id' => 1, 'healthInsurance' => (object) ['plan' => 'custom_p']],
            (object) ['id' => 2, 'healthInsurance' => (object) ['plan' => null]],
        ]);
        $filter = new \ReflectionMethod(SendNotificationController::class, 'filterEnrolleesByPlanCheck');
        $this->assertSame([1], $filter->invoke(new SendNotificationController(), $enrollees, $notification)->pluck('id')->values()->all());
        $notification->plan_check = 'CUSTOM OR BLANK';
        $this->assertSame([1, 2], $filter->invoke(new SendNotificationController(), $enrollees, $notification)->pluck('id')->values()->all());
        $notification->plan_check = 'NONE';
        $this->assertCount(2, $filter->invoke(new SendNotificationController(), $enrollees, $notification));
        $notification->plan_check = 'MISSING';
        $this->expectException(\RuntimeException::class);
        $filter->invoke(new SendNotificationController(), $enrollees, $notification);
    }

    public function test_migrated_checker_uses_its_name_instead_of_company_specific_rules(): void
    {
        DB::table('cm_notification')->insert([
            'enrollment_id' => 1, 'plan_check' => 'GOLD', 'deleted_at' => null,
        ]);
        $this->migrate();
        $notification = new Notification(['plan_check' => 'GOLD']);
        $notification->setRelation('enrollment', Enrollment::findOrFail(1));
        $enrollees = collect([
            (object) ['id' => 1, 'healthInsurance' => (object) ['plan' => 'GOLD_P']],
            (object) ['id' => 2, 'healthInsurance' => (object) ['plan' => 'COMPETITIVE']],
            (object) ['id' => 3, 'healthInsurance' => (object) ['plan' => null]],
        ]);
        $filter = new \ReflectionMethod(SendNotificationController::class, 'filterEnrolleesByPlanCheck');
        $this->assertSame([1], $filter->invoke(new SendNotificationController(), $enrollees, $notification)->pluck('id')->values()->all());
    }

    public function test_notification_filter_matches_plan_inside_checker_name(): void
    {
        $this->migrate();
        $enrollment = Enrollment::findOrFail(1);
        (new EnrollmentPlanCheckerService())->sync($enrollment, ['MAXICARE FAMILY COVERAGE PLAN']);
        $notification = new Notification(['plan_check' => 'MAXICARE FAMILY COVERAGE PLAN']);
        $notification->setRelation('enrollment', $enrollment);
        $enrollees = collect([
            (object) ['id' => 1, 'healthInsurance' => (object) ['plan' => 'family']],
            (object) ['id' => 2, 'healthInsurance' => (object) ['plan' => 'SINGLE']],
            (object) ['id' => 3, 'healthInsurance' => (object) ['plan' => null]],
        ]);
        $filter = new \ReflectionMethod(SendNotificationController::class, 'filterEnrolleesByPlanCheck');
        $this->assertSame([1], $filter->invoke(new SendNotificationController(), $enrollees, $notification)->pluck('id')->values()->all());
    }

    public function test_dependent_notice_validation_requires_https_and_enabled_messages(): void
    {
        $input = [
            'plan_checker_notice' => [
                'checker_id' => 1, 'name' => 'GOLD', 'snapshot_url' => 'http://example.com',
                'initial_enabled' => true, 'initial_message' => ' ',
                'third_enabled' => false, 'third_message' => null,
                'submit_enabled' => false, 'submit_message' => null,
            ],
            'expected_plan_checker_notice' => null,
        ];
        $request = new UpdateEnrollmentRequest($input);
        $validator = \Validator::make($input, $request->rules());
        $request->withValidator($validator);
        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('plan_checker_notice.snapshot_url', $validator->errors()->messages());
        $this->assertArrayHasKey('plan_checker_notice.initial_message', $validator->errors()->messages());

        $input['plan_checker_notice']['snapshot_url'] = 'https://example.com/snapshot';
        $input['plan_checker_notice']['initial_message'] = 'Please review.';
        $request = new UpdateEnrollmentRequest($input);
        $validator = \Validator::make($input, $request->rules());
        $request->withValidator($validator);
        $this->assertTrue($validator->passes(), json_encode($validator->errors()->messages()));

        $input['plan_checker_notice']['snapshot_url'] = null;
        $request = new UpdateEnrollmentRequest($input);
        $validator = \Validator::make($input, $request->rules());
        $request->withValidator($validator);
        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('plan_checker_notice.snapshot_url', $validator->errors()->messages());

        $input['plan_checker_notice']['initial_enabled'] = false;
        $request = new UpdateEnrollmentRequest($input);
        $validator = \Validator::make($input, $request->rules());
        $request->withValidator($validator);
        $this->assertTrue($validator->passes(), json_encode($validator->errors()->messages()));
    }

    public function test_dependent_endpoint_returns_most_specific_enabled_matching_notice(): void
    {
        $this->migrate();
        $migration = require base_path('Modules/ClientMasterlist/Database/migrations/2026_12_08_000001_add_dependent_notice_to_plan_checkers.php');
        $migration->up();
        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid');
            $table->unsignedBigInteger('enrollment_id');
            $table->softDeletes();
        });
        Schema::create('cm_dependent', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('principal_id');
            $table->softDeletes();
        });
        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('principal_id')->nullable();
            $table->unsignedBigInteger('dependent_id')->nullable();
            $table->string('plan')->nullable();
        });
        DB::table('cm_principal')->insert(['id' => 1, 'uuid' => 'test-uuid', 'enrollment_id' => 1]);
        DB::table('cm_health_insurance')->insert(['principal_id' => 1, 'plan' => 'PLATINUM PLUS']);
        $enrollment = Enrollment::findOrFail(1);
        (new EnrollmentPlanCheckerService())->sync($enrollment, ['PLATINUM', 'PLATINUM OR BLANK', 'PLATINUM PLUS']);
        $notice = [
            'snapshot_url' => 'https://example.com',
            'initial_enabled' => true, 'initial_message' => 'Review',
            'third_enabled' => false, 'third_message' => null,
            'submit_enabled' => false, 'submit_message' => null,
        ];
        foreach ($enrollment->planCheckers as $checker) {
            $checker->update(['dependent_notice' => $notice]);
        }
        $controller = new EnrolleeManageDependentController();
        $result = $controller->show('test-uuid')->getData(true);
        $this->assertSame('PLATINUM PLUS', $result['dependent_notice']['checker_name']);
        $this->assertArrayNotHasKey('plan_checkers', $result['enrollment']);

        DB::table('cm_health_insurance')->where('principal_id', 1)->update(['plan' => 'PLATINUM']);
        $result = $controller->show('test-uuid')->getData(true);
        $this->assertSame('PLATINUM PLUS', $result['dependent_notice']['checker_name']);

        $enrollment->planCheckers()->where('name', 'PLATINUM PLUS')->update(['dependent_notice' => null]);
        $result = $controller->show('test-uuid')->getData(true);
        $this->assertSame('PLATINUM', $result['dependent_notice']['checker_name']);

        DB::table('cm_health_insurance')->where('principal_id', 1)->update(['plan' => null]);
        $result = $controller->show('test-uuid')->getData(true);
        $this->assertSame('PLATINUM OR BLANK', $result['dependent_notice']['checker_name']);

        $enrollment->planCheckers()->update(['dependent_notice' => null]);
        $this->assertNull($controller->show('test-uuid')->getData(true)['dependent_notice']);
    }

    public function test_notice_update_persists_without_overwriting_other_checkers_and_rejects_stale_edits(): void
    {
        $this->migrate();
        $migration = require base_path('Modules/ClientMasterlist/Database/migrations/2026_12_08_000001_add_dependent_notice_to_plan_checkers.php');
        $migration->up();
        $enrollment = Enrollment::findOrFail(1);
        (new EnrollmentPlanCheckerService())->sync($enrollment, ['GOLD', 'SILVER']);
        $checker = $enrollment->planCheckers()->where('name', 'GOLD')->firstOrFail();
        $notice = [
            'snapshot_url' => 'https://example.com/snapshot',
            'initial_enabled' => true, 'initial_message' => 'Review',
            'third_enabled' => false, 'third_message' => null,
            'submit_enabled' => false, 'submit_message' => null,
        ];
        $input = [
            'plan_checker_notice' => array_merge(['checker_id' => $checker->id, 'name' => 'GOLD'], $notice),
            'expected_plan_checker_notice' => null,
        ];
        $request = UpdateEnrollmentRequest::create('/', 'PUT', $input);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        $controller = new class(new EnrollmentPayloadService(), new EnrollmentAccessService(), new EnrollmentPlanCheckerService()) extends EnrollmentController {
            protected function logUpdate($model, array $oldValues, ?array $metadata = null): \Modules\ClientMasterlist\App\Models\ActionLog
            {
                return new \Modules\ClientMasterlist\App\Models\ActionLog();
            }
        };
        $controller->update($request, 1);
        $this->assertSame($notice, $checker->fresh()->dependent_notice);
        $this->assertNull($enrollment->planCheckers()->where('name', 'SILVER')->firstOrFail()->dependent_notice);

        $this->expectException(ValidationException::class);
        $controller->update($request, 1);
    }
}
