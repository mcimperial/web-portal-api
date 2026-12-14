<?php

namespace Tests\Unit;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMasterlist\App\Http\Controllers\EnrolleeController;
use Modules\ClientMasterlist\App\Http\Controllers\ImportEnrolleeController;
use Modules\ClientMasterlist\App\Http\Controllers\SendNotificationController;
use Tests\TestCase;

class ImportEnrolleeAwaitingDeletionApprovalTest extends TestCase
{
    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databasePath = tempnam(sys_get_temp_dir(), 'import_test_');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->databasePath]);
        DB::purge('sqlite');

        Schema::create('company', function (Blueprint $table): void {
            $table->id();
            $table->string('company_code');
            $table->softDeletes();
        });
        Schema::create('cm_insurance_provider', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('insurance_provider_id');
            $table->boolean('with_awaiting_deletion_approval');
            $table->boolean('with_lowercase_output')->default(false);
            $table->softDeletes();
        });
        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable();
            $table->unsignedInteger('enrollment_id');
            $table->string('employee_id');
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('email1')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->string('enrollment_status')->default('PENDING');
            $table->date('employment_end_date')->nullable();
            $table->date('temp_end_date')->nullable();
            $table->date('back_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('principal_id')->nullable();
            $table->boolean('is_company_paid')->default(false);
            $table->boolean('is_skipping')->default(false);
            $table->string('status')->nullable();
            $table->string('certificate_number')->nullable();
            $table->date('coverage_end_date')->nullable();
            $table->timestamps();
        });
        Schema::create('cm_import_temp_data', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('enrollment_id');
            $table->date('import_date');
            $table->unsignedInteger('row_number');
            $table->text('column_names');
            $table->text('row_data');
            $table->timestamps();
        });
        Schema::create('cm_import_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('enrollment_id')->nullable();
            $table->dateTime('import_date');
            $table->integer('total_principals');
            $table->integer('total_dependents');
            $table->integer('principals_created');
            $table->integer('principals_updated');
            $table->integer('dependents_created');
            $table->integer('dependents_updated');
            $table->text('import_details');
            $table->string('date_format_detected');
            $table->string('date_format_confidence');
            $table->string('status');
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
        DB::table('company')->insert(['id' => 1, 'company_code' => 'COMPANY']);
        DB::table('cm_insurance_provider')->insert(['id' => 1, 'title' => 'PROVIDER']);
        DB::table('cm_enrollment')->insert([
            'id' => 1, 'company_id' => 1, 'insurance_provider_id' => 1,
            'with_awaiting_deletion_approval' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::disconnect('sqlite');
        unlink($this->databasePath);

        parent::tearDown();
    }

    public function test_future_employee_end_date_is_not_moved_to_awaiting_deletion_approval(): void
    {
        Carbon::setTestNow('2026-11-27');

        $enrolleeData = [
            'employee_id' => 'EMP-001',
            'employee_end_date' => '2026-11-28',
        ];
        $healthInsuranceData = [];

        $this->applyAwaitingDeletionApprovalState($enrolleeData, $healthInsuranceData);

        $this->assertSame([
            'employee_id' => 'EMP-001',
            'employee_end_date' => '2026-11-28',
        ], $enrolleeData);
        $this->assertSame([], $healthInsuranceData);
    }

    public function test_today_employee_end_date_is_moved_to_awaiting_deletion_approval(): void
    {
        Carbon::setTestNow('2026-11-27');

        $enrolleeData = [
            'employee_id' => 'EMP-002',
            'employment_end_date' => '2026-11-27',
            'enrollment_status' => 'APPROVED',
        ];
        $healthInsuranceData = [
            'coverage_end_date' => '2026-11-27',
        ];

        $this->applyAwaitingDeletionApprovalState($enrolleeData, $healthInsuranceData);

        $this->assertSame('2026-11-27', $enrolleeData['temp_end_date']);
        $this->assertSame('AWAITING-DELETION-APPROVAL', $enrolleeData['enrollment_status']);
        $this->assertSame('ACTIVE', $enrolleeData['status']);
        $this->assertArrayNotHasKey('employment_end_date', $enrolleeData);
        $this->assertArrayNotHasKey('coverage_end_date', $healthInsuranceData);
    }

    public function test_both_imports_ignore_future_employee_end_dates_and_preserve_existing_status(): void
    {
        Carbon::setTestNow('2026-11-27');

        foreach (['import', 'importWithCompanyAndProvider'] as $method) {
            foreach ([true, false] as $approvalEnabled) {
                DB::table('cm_enrollment')->where('id', 1)->update(['with_awaiting_deletion_approval' => $approvalEnabled]);
                $id = $method . (int) $approvalEnabled;
                DB::table('cm_principal')->insert([
                    'employee_id' => $id,
                    'enrollment_id' => 1,
                    'enrollment_status' => 'PENDING',
                    'status' => 'INACTIVE',
                    'employment_end_date' => '2026-12-10',
                ]);
                $row = [
                    'employee_id' => $id, 'relation' => 'PRINCIPAL',
                    'employment_end_date' => ' 11/28/2026 ',
                    'certificate_number' => 'CERT-1',
                    'company_code' => 'COMPANY', 'insurance_provider_title' => 'PROVIDER',
                ];
                if ($method === 'import') {
                    unset($row['company_code'], $row['insurance_provider_title']);
                }

                $response = (new ImportEnrolleeController())->$method(new Request([
                    'enrollment_id' => 1, 'date_format' => 'mdy', 'enrollees' => [$row],
                ]));

                $this->assertSame(200, $response->getStatusCode(), $response->getContent());
                $this->assertDatabaseHas('cm_principal', [
                    'employee_id' => $id, 'status' => 'INACTIVE', 'enrollment_status' => 'PENDING',
                    'employment_end_date' => '2026-12-10', 'temp_end_date' => null,
                ]);
            }
        }
    }

    public function test_future_end_date_does_not_prevent_separately_mapped_statuses(): void
    {
        Carbon::setTestNow('2026-11-27');

        foreach (['import', 'importWithCompanyAndProvider'] as $method) {
            $id = 'MAPPED-' . $method;
            DB::table('cm_principal')->insert([
                'employee_id' => $id, 'enrollment_id' => 1,
                'enrollment_status' => 'PENDING', 'status' => 'ACTIVE',
            ]);
            $row = [
                'employee_id' => $id, 'relation' => 'PRINCIPAL',
                'employee_end_date' => '28/11/2026',
                'status' => 'INACTIVE', 'enrollment_status' => 'ON-HOLD',
                'company_code' => 'COMPANY', 'insurance_provider_title' => 'PROVIDER',
            ];
            if ($method === 'import') {
                unset($row['company_code'], $row['insurance_provider_title']);
            }

            $response = (new ImportEnrolleeController())->$method(new Request([
                'enrollment_id' => 1, 'date_format' => 'dmy', 'enrollees' => [$row],
            ]));

            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $this->assertDatabaseHas('cm_principal', [
                'employee_id' => $id, 'status' => 'INACTIVE', 'enrollment_status' => 'ON-HOLD',
                'employment_end_date' => null, 'temp_end_date' => null,
            ]);
        }
    }

    public function test_due_end_dates_still_move_to_awaiting_approval(): void
    {
        Carbon::setTestNow('2026-11-27');

        foreach (['2026-11-26', '2026-11-27'] as $date) {
            $row = ['employee_id' => $date, 'employment_end_date' => $date];
            $insurance = [];
            $this->applyAwaitingDeletionApprovalState($row, $insurance);

            $this->assertSame($date, $row['temp_end_date']);
            $this->assertSame('AWAITING-DELETION-APPROVAL', $row['enrollment_status']);
        }
    }

    public function test_both_imports_persist_due_dates_for_approval_and_ignore_future_dates_on_new_members(): void
    {
        Carbon::setTestNow('2026-11-27');

        foreach (['import', 'importWithCompanyAndProvider'] as $method) {
            $rows = [];
            foreach (['2026-11-26', '2026-11-27', '2026-11-28'] as $date) {
                $row = [
                    'employee_id' => $method . $date, 'relation' => 'PRINCIPAL',
                    'employment_end_date' => $date,
                ];
                if ($method === 'importWithCompanyAndProvider') {
                    $row += ['company_code' => 'COMPANY', 'insurance_provider_title' => 'PROVIDER'];
                }
                $rows[] = $row;
            }

            $response = (new ImportEnrolleeController())->$method(new Request([
                'enrollment_id' => 1, 'enrollees' => $rows,
            ]));

            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            foreach (['2026-11-26', '2026-11-27'] as $date) {
                $this->assertDatabaseHas('cm_principal', [
                    'employee_id' => $method . $date, 'status' => 'ACTIVE',
                    'enrollment_status' => 'AWAITING-DELETION-APPROVAL',
                    'employment_end_date' => null, 'temp_end_date' => $date,
                ]);
            }
            $this->assertDatabaseHas('cm_principal', [
                'employee_id' => $method . '2026-11-28', 'status' => 'ACTIVE',
                'enrollment_status' => 'PENDING', 'employment_end_date' => null, 'temp_end_date' => null,
            ]);
        }
    }

    public function test_notification_csv_excludes_future_dates_even_with_awaiting_status(): void
    {
        Carbon::setTestNow('2026-11-27');
        foreach ([
            ['employee_id' => 'FUTURE-TEMP', 'enrollment_status' => 'AWAITING-DELETION-APPROVAL', 'temp_end_date' => '2026-11-28'],
            ['employee_id' => 'FUTURE-EMPLOYMENT', 'enrollment_status' => 'AWAITING-DELETION-APPROVAL', 'employment_end_date' => '2026-11-28'],
            ['employee_id' => 'FUTURE-EMPLOYMENT-PAST-TEMP', 'temp_end_date' => '2026-11-26', 'employment_end_date' => '2026-11-28'],
            ['employee_id' => 'FUTURE-TEMP-PAST-EMPLOYMENT', 'temp_end_date' => '2026-11-28', 'employment_end_date' => '2026-11-26'],
            ['employee_id' => 'TODAY', 'temp_end_date' => '2026-11-27'],
            ['employee_id' => 'PAST', 'temp_end_date' => '2026-11-26'],
            ['employee_id' => 'PAST-EMPLOYMENT', 'enrollment_status' => 'AWAITING-DELETION-APPROVAL', 'employment_end_date' => '2026-11-26'],
            ['employee_id' => 'NO-DATE', 'enrollment_status' => 'AWAITING-DELETION-APPROVAL'],
        ] as $row) {
            DB::table('cm_principal')->insert($row + ['enrollment_id' => 1]);
        }

        $method = new \ReflectionMethod(SendNotificationController::class, 'generateAwaitingDeletionApprovalCsvAttachment');
        $method->setAccessible(true);
        $attachment = $method->invoke(new SendNotificationController(), ['enrollment_id' => 1]);

        $this->assertNotNull($attachment);
        try {
            $lines = file($attachment['path'], FILE_IGNORE_NEW_LINES);
            $ids = array_map(fn ($line) => str_getcsv($line)[0], array_slice($lines, 1));
            $this->assertSame(['NO-DATE', 'PAST', 'PAST-EMPLOYMENT', 'TODAY'], $ids);
            $this->assertSame(4, $attachment['data_rows']);
        } finally {
            unlink($attachment['path']);
            unlink($attachment['temp_path']);
        }
    }

    public function test_billing_select_excludes_future_dates_without_hiding_records_from_normal_select(): void
    {
        Carbon::setTestNow('2026-11-27');
        foreach ([
            ['employee_id' => 'FUTURE', 'employment_end_date' => '2026-11-28'],
            ['employee_id' => 'TEMP', 'temp_end_date' => '2026-11-28'],
            ['employee_id' => 'DUE', 'employment_end_date' => '2026-11-27'],
        ] as $row) {
            DB::table('cm_principal')->insert($row + ['enrollment_id' => 1]);
        }

        $controller = new EnrolleeController();
        $request = Request::create('/enrollees/select', 'GET', ['enrollment_id' => 1, 'exclude_future_end_dates' => 1]);
        $this->assertSame(['DUE'], array_column($controller->getAllForSelect($request)->getData(true), 'employee_id'));

        $request = Request::create('/enrollees/select', 'GET', ['enrollment_id' => 1]);
        $this->assertCount(3, $controller->getAllForSelect($request)->getData(true));
    }

    public function test_import_comparison_excludes_future_dated_existing_members_without_creating_false_unmatched_rows(): void
    {
        Carbon::setTestNow('2026-11-27');
        foreach ([
            ['employee_id' => 'FUTURE', 'employment_end_date' => '2026-11-28'],
            ['employee_id' => 'TEMP', 'temp_end_date' => '2026-11-28'],
            ['employee_id' => 'DUE', 'employment_end_date' => '2026-11-27'],
        ] as $index => $row) {
            DB::table('cm_principal')->insert($row + ['enrollment_id' => 1, 'enrollment_status' => 'APPROVED']);
            DB::table('cm_import_temp_data')->insert([
                'enrollment_id' => 1, 'import_date' => '2026-11-27', 'row_number' => $index + 1,
                'column_names' => json_encode(['employee_id', 'enrollment_status']),
                'row_data' => json_encode(['employee_id' => $row['employee_id'], 'enrollment_status' => 'APPROVED']),
            ]);
        }

        $response = (new ImportEnrolleeController())->compareTempImportData(new Request(['enrollment_id' => 1]));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = $response->getData(true);
        $this->assertSame(['DUE'], array_column($data['results'], 'employee_id'));
        $this->assertSame(1, $data['summary']['matched']);
        $this->assertSame(0, $data['summary']['unmatched']);
    }

    private function applyAwaitingDeletionApprovalState(array &$enrolleeData, array &$healthInsuranceData): void
    {
        $controller = new ImportEnrolleeController();
        $method = new \ReflectionMethod($controller, 'applyAwaitingDeletionApprovalState');
        $method->setAccessible(true);
        $method->invokeArgs($controller, [&$enrolleeData, &$healthInsuranceData, 'ymd']);
    }
}
