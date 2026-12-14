<?php

namespace Tests\Unit;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Modules\ClientMasterlist\App\Http\Controllers\BillingController;
use Tests\TestCase;

class BillingControllerLookerValidationStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::dropIfExists('cm_health_insurance');
        Schema::dropIfExists('cm_dependent');
        Schema::dropIfExists('cm_principal');

        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('enrollment_id');
            $table->string('employee_id')->nullable();
            $table->string('member_id')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('suffix')->nullable();
            $table->string('enrollment_status')->nullable();
            $table->date('employment_end_date')->nullable();
            $table->date('temp_end_date')->nullable();
            $table->dateTime('submission_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('principal_id')->nullable();
            $table->unsignedInteger('dependent_id')->nullable();
            $table->date('coverage_start_date')->nullable();
            $table->date('coverage_end_date')->nullable();
            $table->string('certificate_number')->nullable();
        });

        Schema::create('cm_dependent', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('principal_id');
            $table->string('employee_id')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('suffix')->nullable();
            $table->string('enrollment_status')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function test_modal_billing_dependent_pending_uses_principal_approved_status(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 301,
            'enrollment_id' => 99,
            'employee_id' => 'principal-301',
            'member_id' => null,
            'enrollment_status' => 'APPROVED',
            'submission_date' => Carbon::now()->subDays(3),
            'deleted_at' => null,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        DB::table('cm_dependent')->insert([
            'id' => 401,
            'principal_id' => 301,
            'employee_id' => 'mwp6dg9',
            'birth_date' => '1970-02-13',
            'enrollment_status' => 'FOR-APPROVAL',
            'deleted_at' => null,
            'created_at' => Carbon::now()->subDays(2),
            'updated_at' => Carbon::now()->subDays(2),
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 501,
            'principal_id' => null,
            'dependent_id' => 401,
            'coverage_start_date' => '2026-11-01',
            'coverage_end_date' => null,
            'certificate_number' => '1168011146916708',
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveModalBillingStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_NO' => 'mwp6dg9',
                'BIRTH_DATE' => '1970-02-13',
            ],
            'EMPLOYEE_NO',
            'BIRTH_DATE',
            11,
            2026
        );

        $this->assertSame('ACTIVE', $result['row_data']['SYSTEM_STATUS']);
        $this->assertSame('1168011146916708', $result['row_data']['ACCOUNT_NO']);
        $this->assertSame('2026-11-01', $result['row_data']['COVERAGE_START_DATE']);
        $this->assertNull($result['row_data']['COVERAGE_END_DATE']);
    }

    public function test_uploaded_employee_number_suffix_is_ignored_for_billing_validation(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 901,
            'enrollment_id' => 99,
            'employee_id' => 'mj6vn4w',
            'member_id' => null,
            'birth_date' => '1990-01-01',
            'enrollment_status' => 'APPROVED',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 902,
            'principal_id' => 901,
            'coverage_start_date' => '2026-01-01',
            'coverage_end_date' => null,
            'certificate_number' => 'CERT-902',
        ]);

        $controller = new BillingController();
        $modalMethod = new \ReflectionMethod($controller, 'resolveModalBillingStatus');
        $modalMethod->setAccessible(true);
        $modalResult = $modalMethod->invoke(
            $controller,
            99,
            [
                'EMP_NO' => 'mj6vn4w-5024',
                'BIRTH_DATE' => '1990-01-01',
            ],
            'EMP_NO',
            'BIRTH_DATE',
            11,
            2026
        );

        $lookerMethod = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $lookerMethod->setAccessible(true);
        $lookerResult = $lookerMethod->invoke(
            $controller,
            99,
            [
                'EMP_NO' => 'mj6vn4w-5024',
                'STATUS' => 'ENROLLED',
            ],
            'EMP_NO',
            'STATUS',
            'looker_file_validation'
        );
        $activeListResult = $lookerMethod->invoke(
            $controller,
            99,
            ['EMP_NO' => 'mj6vn4w-5024'],
            'EMP_NO',
            null,
            'active_list_validation'
        );

        $this->assertSame(901, $modalResult['principal_id']);
        $this->assertSame(901, $lookerResult['principal_id']);
        $this->assertTrue($lookerResult['row_data']['MATCHED']);
        $this->assertSame(901, $activeListResult['principal_id']);

        $normalizeMethod = new \ReflectionMethod($controller, 'normalizeUploadedEmployeeId');
        $normalizeMethod->setAccessible(true);
        $this->assertSame('MJ6VN4W', $normalizeMethod->invoke($controller, 'mj6vn4w-5024'));
        $this->assertSame('MJ6VN4W-AB', $normalizeMethod->invoke($controller, 'mj6vn4w-AB'));
    }

    public function test_modal_billing_recon_report_2_only_includes_certificated_open_principals_and_dependents(): void
    {
        DB::table('cm_principal')->insert([
            [
                'id' => 310,
                'enrollment_id' => 99,
                'employee_id' => 'principal-open',
                'birth_date' => '1980-01-01',
                'enrollment_status' => 'APPROVED',
                'deleted_at' => null,
            ],
            [
                'id' => 311,
                'enrollment_id' => 99,
                'employee_id' => 'principal-closed',
                'birth_date' => '1981-01-01',
                'enrollment_status' => 'APPROVED',
                'deleted_at' => null,
            ],
        ]);

        DB::table('cm_dependent')->insert([
            [
                'id' => 410,
                'principal_id' => 310,
                'employee_id' => 'dependent-open',
                'birth_date' => '2000-01-01',
                'enrollment_status' => 'APPROVED',
                'deleted_at' => null,
            ],
            [
                'id' => 411,
                'principal_id' => 310,
                'employee_id' => 'dependent-closed',
                'birth_date' => '2001-01-01',
                'enrollment_status' => 'APPROVED',
                'deleted_at' => null,
            ],
        ]);

        DB::table('cm_health_insurance')->insert([
            [
                'principal_id' => 310,
                'dependent_id' => null,
                'certificate_number' => 'CERT-310',
                'coverage_end_date' => null,
            ],
            [
                'principal_id' => 311,
                'dependent_id' => null,
                'certificate_number' => 'CERT-311',
                'coverage_end_date' => '2026-01-31',
            ],
            [
                'principal_id' => null,
                'dependent_id' => 410,
                'certificate_number' => 'CERT-410',
                'coverage_end_date' => null,
            ],
            [
                'principal_id' => null,
                'dependent_id' => 411,
                'certificate_number' => null,
                'coverage_end_date' => null,
            ],
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'buildModalSystemNotFoundReport');
        $method->setAccessible(true);

        $rows = $method->invoke(
            $controller,
            99,
            [],
            'EMPLOYEE_ID',
            'BIRTH_DATE'
        );

        $targets = array_map(
            static fn ($row) => ($row['dependent_id'] ? 'dependent:' : 'principal:') .
                ($row['dependent_id'] ?? $row['principal_id']),
            $rows
        );
        sort($targets);

        $this->assertSame(['dependent:410', 'principal:310'], $targets);

        $resolveMethod = new \ReflectionMethod($controller, 'resolveModalBillingStatus');
        $resolveMethod->setAccessible(true);

        $closedPrincipal = $resolveMethod->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'principal-closed',
                'BIRTH_DATE' => '1981-01-01',
            ],
            'EMPLOYEE_ID',
            'BIRTH_DATE',
            11,
            2026
        );

        $uncertificatedDependent = $resolveMethod->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'dependent-closed',
                'BIRTH_DATE' => '2001-01-01',
            ],
            'EMPLOYEE_ID',
            'BIRTH_DATE',
            11,
            2026
        );

        $this->assertSame('INACTIVE', $closedPrincipal['row_data']['SYSTEM_STATUS']);
        $this->assertSame(311, $closedPrincipal['principal_id']);
        $this->assertSame('PENDING_HMO', $uncertificatedDependent['row_data']['SYSTEM_STATUS']);
        $this->assertSame(411, $uncertificatedDependent['dependent_id']);
    }

    public function test_billing_reports_exclude_existing_future_dates_for_new_and_stored_imports(): void
    {
        Carbon::setTestNow('2026-12-14');
        try {
            Schema::create('cm_enrollment', function (Blueprint $table): void {
                $table->increments('id');
                $table->boolean('with_lowercase_output')->default(false);
                $table->string('employee_id_case')->default('ORIGINAL');
                $table->softDeletes();
            });
            Schema::create('cm_billing_records', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('enrollment_id');
                $table->string('billing_type');
                $table->integer('billing_month')->nullable();
                $table->integer('billing_year')->nullable();
                $table->unsignedInteger('principal_id')->nullable();
                $table->unsignedInteger('dependent_id')->nullable();
                $table->string('source_file_name')->nullable();
                $table->string('sheet_name')->nullable();
                $table->unsignedInteger('source_row_number');
                $table->text('column_names');
                $table->string('employee_id_column_key')->nullable();
                $table->text('row_data');
                $table->unsignedInteger('imported_by_user_id')->nullable();
                $table->timestamps();
            });
            DB::table('cm_enrollment')->insert(['id' => 99]);
            foreach ([
                ['id' => 1, 'employee_id' => 'FUTURE', 'employment_end_date' => '2026-12-15'],
                ['id' => 2, 'employee_id' => 'TODAY', 'employment_end_date' => '2026-12-14'],
                ['id' => 3, 'employee_id' => 'FUTURE-TEMP', 'temp_end_date' => '2026-12-15'],
                ['id' => 4, 'employee_id' => 'LATER-CHANGED'],
                ['id' => 5, 'employee_id' => 'NOT-UPLOADED-FUTURE', 'temp_end_date' => '2026-12-15'],
            ] as $principal) {
                DB::table('cm_principal')->insert($principal + [
                    'enrollment_id' => 99, 'enrollment_status' => 'APPROVED', 'birth_date' => '1990-01-01',
                ]);
                DB::table('cm_health_insurance')->insert([
                    'principal_id' => $principal['id'], 'certificate_number' => 'CERT-' . $principal['id'],
                ]);
            }

            $controller = new BillingController();
            $response = $controller->store(new Request([
                'enrollment_id' => 99,
                'billing_type' => 'active_list_validation',
                'employee_id_column_key' => 'EMPLOYEE_ID',
                'columns' => ['EMPLOYEE_ID'],
                'rows' => array_map(
                    fn ($id, $index) => ['source_row_number' => $index, 'row_data' => ['EMPLOYEE_ID' => $id]],
                    ['FUTURE', 'TODAY', 'FUTURE-TEMP', 'LATER-CHANGED'],
                    [1, 2, 3, 4]
                ),
            ]));

            $this->assertSame(201, $response->getStatusCode(), $response->getContent());
            $data = $response->getData(true);
            $this->assertSame(['TODAY', 'LATER-CHANGED'], array_column($data['reports']['recon_report_1'], 'EMPLOYEE_ID'));
            $this->assertSame([], $data['reports']['recon_report_2']);
            $this->assertSame(4, DB::table('cm_billing_records')->count());

            DB::table('cm_principal')->where('id', 4)->update(['temp_end_date' => '2026-12-15']);
            DB::table('cm_billing_records')->where('source_row_number', 1)->update([
                'principal_id' => null,
                'employee_id_column_key' => null,
            ]);
            $stored = $controller->index(Request::create('/billing', 'GET', [
                'enrollment_id' => 99, 'billing_type' => 'active_list_validation',
                'include_reports' => true,
            ]))->getData(true);
            $this->assertSame(['TODAY'], array_column($stored['reports']['recon_report_1'], 'EMPLOYEE_ID'));
            $this->assertSame([], $stored['reports']['recon_report_2']);
            $this->assertCount(4, $stored['records']);

            DB::table('cm_dependent')->insert([
                'id' => 10, 'principal_id' => 1, 'employee_id' => 'FUTURE-DEPENDENT',
                'enrollment_status' => 'APPROVED', 'birth_date' => '2000-01-01',
            ]);
            DB::table('cm_health_insurance')->insert([
                'dependent_id' => 10, 'certificate_number' => 'CERT-DEPENDENT',
            ]);
            $method = new \ReflectionMethod($controller, 'buildModalSystemNotFoundReport');
            $method->setAccessible(true);
            $modalReport = $method->invoke($controller, 99, [], 'EMPLOYEE_ID', 'BIRTH_DATE');
            $this->assertSame(['TODAY'], array_column($modalReport, 'employee_id'));

            $method = new \ReflectionMethod($controller, 'buildModalSystemNotFoundReportFromStoredRecords');
            $method->setAccessible(true);
            $storedModalReport = $method->invoke($controller, 99, [], []);
            $this->assertSame(['TODAY'], array_column($storedModalReport, 'employee_id'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_looker_validation_marks_approved_without_end_date_as_active_and_matched(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 101,
            'enrollment_id' => 99,
            'employee_id' => 'm7rxvrp',
            'member_id' => null,
            'enrollment_status' => 'APPROVED',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 201,
            'principal_id' => 101,
            'coverage_start_date' => '2025-12-01',
            'coverage_end_date' => null,
            'certificate_number' => '1168011146811925',
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'm7rxvrp',
                'STATUS' => 'ENROLLED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('ACTIVE', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
        $this->assertSame('2025-12-01', $result['row_data']['COVERAGE_START_DATE']);
        $this->assertNull($result['row_data']['COVERAGE_END_DATE']);
    }

    public function test_looker_validation_marks_awaiting_deletion_approval_without_end_date_as_active_and_matched(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 111,
            'enrollment_id' => 99,
            'employee_id' => 'awaiting-delete-approval',
            'member_id' => null,
            'enrollment_status' => 'AWAITING-DELETION-APPROVAL',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 211,
            'principal_id' => 111,
            'coverage_start_date' => '2025-12-01',
            'coverage_end_date' => null,
            'certificate_number' => 'CERT-111',
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'awaiting-delete-approval',
                'STATUS' => 'ENROLLED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('ACTIVE', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_looker_validation_keeps_awaiting_deletion_approval_active_even_with_past_end_date(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 112,
            'enrollment_id' => 99,
            'employee_id' => '35knree',
            'member_id' => null,
            'enrollment_status' => 'AWAITING-DELETION-APPROVAL',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 212,
            'principal_id' => 112,
            'coverage_start_date' => '2025-10-01',
            'coverage_end_date' => '2025-10-31',
            'certificate_number' => 'CERT-112',
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => '35knree',
                'STATUS' => 'ENROLLED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('ACTIVE', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_looker_validation_maps_resigned_with_certificate_to_terminated(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 102,
            'enrollment_id' => 99,
            'employee_id' => 'resigned-cert',
            'member_id' => null,
            'enrollment_status' => 'RESIGNED',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 202,
            'principal_id' => 102,
            'coverage_start_date' => '2025-11-01',
            'coverage_end_date' => '2025-11-30',
            'certificate_number' => 'CERT-1002',
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'resigned-cert',
                'STATUS' => 'TERMINATED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('TERMINATED', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_looker_validation_treats_not_enrolled_as_match_for_terminated(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 105,
            'enrollment_id' => 99,
            'employee_id' => 'not-enrolled-terminated',
            'member_id' => null,
            'enrollment_status' => 'RESIGNED',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 205,
            'principal_id' => 105,
            'coverage_start_date' => '2025-11-01',
            'coverage_end_date' => '2025-11-30',
            'certificate_number' => 'CERT-1005',
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'not-enrolled-terminated',
                'STATUS' => 'NOT_ENROLLED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('TERMINATED', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_looker_validation_maps_resigned_without_certificate_to_inactive_did_not_take_action(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 103,
            'enrollment_id' => 99,
            'employee_id' => 'resigned-no-cert',
            'member_id' => null,
            'enrollment_status' => 'RESIGNED',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 203,
            'principal_id' => 103,
            'coverage_start_date' => '2025-11-01',
            'coverage_end_date' => null,
            'certificate_number' => null,
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'resigned-no-cert',
                'STATUS' => 'INACTIVE - DID NOT TAKE ACTION',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('INACTIVE - DID NOT TAKE ACTION', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_looker_validation_treats_not_enrolled_as_match_for_inactive_did_not_take_action(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 106,
            'enrollment_id' => 99,
            'employee_id' => 'not-enrolled-inactive-dnta',
            'member_id' => null,
            'enrollment_status' => 'RESIGNED',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 206,
            'principal_id' => 106,
            'coverage_start_date' => '2025-11-01',
            'coverage_end_date' => null,
            'certificate_number' => null,
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'not-enrolled-inactive-dnta',
                'STATUS' => 'NOT_ENROLLED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('INACTIVE - DID NOT TAKE ACTION', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_looker_not_enrolled_matches_terminated_inactive_and_inactive_did_not_take_action(): void
    {
        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'isLookerStatusMatched');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($controller, 'TERMINATED', 'NOT_ENROLLED'));
        $this->assertTrue($method->invoke($controller, 'INACTIVE', 'NOT_ENROLLED'));
        $this->assertTrue($method->invoke($controller, 'INACTIVE - DID NOT TAKE ACTION', 'NOT_ENROLLED'));
    }

    public function test_looker_validation_maps_opted_out_to_waived(): void
    {
        DB::table('cm_principal')->insert([
            'id' => 104,
            'enrollment_id' => 99,
            'employee_id' => 'opted-out-member',
            'member_id' => null,
            'enrollment_status' => 'OPTED-OUT',
            'deleted_at' => null,
        ]);

        DB::table('cm_health_insurance')->insert([
            'id' => 204,
            'principal_id' => 104,
            'coverage_start_date' => '2025-11-01',
            'coverage_end_date' => null,
            'certificate_number' => null,
        ]);

        $controller = new BillingController();
        $method = new \ReflectionMethod($controller, 'resolveLookerFileValidationStatus');
        $method->setAccessible(true);

        $result = $method->invoke(
            $controller,
            99,
            [
                'EMPLOYEE_ID' => 'opted-out-member',
                'STATUS' => 'WAIVED',
            ],
            'EMPLOYEE_ID',
            'STATUS',
            'looker_file_validation'
        );

        $this->assertSame('WAIVED', $result['row_data']['SYSTEM_STATUS']);
        $this->assertTrue($result['row_data']['MATCHED']);
    }

    public function test_pending_employee_days_are_counted_from_created_at(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 11, 12, 0, 0));

        try {
            $controller = new BillingController();
            $method = new \ReflectionMethod($controller, 'buildModalReconReportRowData');
            $method->setAccessible(true);

            $result = $method->invoke($controller, [
                'SYSTEM_STATUS' => 'PENDING_EMPLOYEE',
                'CREATED_AT' => '2026-11-01',
                'SUBMISSION_DATE' => '2026-11-09',
            ]);

            $this->assertSame(10, $result['DAY(S)']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pending_hmo_days_are_counted_from_submission_date(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 11, 12, 0, 0));

        try {
            $controller = new BillingController();
            $method = new \ReflectionMethod($controller, 'buildModalReconReportRowData');
            $method->setAccessible(true);

            $result = $method->invoke($controller, [
                'SYSTEM_STATUS' => 'PENDING_HMO',
                'CREATED_AT' => '2026-10-01',
                'SUBMISSION_DATE' => '2026-11-07',
            ]);

            $this->assertSame(4, $result['DAY(S)']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
