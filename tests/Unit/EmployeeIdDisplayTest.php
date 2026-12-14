<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMasterlist\App\Http\Controllers\BillingController;
use Modules\ClientMasterlist\App\Http\Controllers\ExportEnrolleesController;
use Modules\ClientMasterlist\App\Http\Requests\Enrollments\UpdateEnrollmentRequest;
use Modules\ClientMasterlist\App\Models\BillingRecord;
use Modules\ClientMasterlist\App\Models\Enrollment;
use Modules\ClientMasterlist\App\Services\Enrollments\EnrollmentPayloadService;
use Tests\TestCase;

class EmployeeIdDisplayTest extends TestCase
{
    public function test_enrollment_choice_is_validated_and_persisted(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
            $table->softDeletes();
        });
        $migration = require base_path('Modules/ClientMasterlist/Database/migrations/2026_12_14_000000_add_employee_id_case_to_cm_enrollment_table.php');
        $migration->up();
        $rules = (new UpdateEnrollmentRequest())->rules();
        $this->assertFalse(validator(['employee_id_case' => 'OTHER'], $rules)->passes());
        $this->assertTrue(validator(['employee_id_case' => 'LOWERCASE'], $rules)->passes());

        $default = Enrollment::create([]);
        $this->assertSame('ORIGINAL', $default->fresh()->employee_id_case);
        $request = new Request(['employee_id_case' => 'LOWERCASE']);
        $payload = (new EnrollmentPayloadService())->prepare(['employee_id_case' => 'LOWERCASE'], $request);
        $default->update($payload);
        $this->assertSame('LOWERCASE', $default->fresh()->employee_id_case);
    }

    public function test_export_employee_id_choice_overrides_general_lowercase_setting(): void
    {
        $method = new \ReflectionMethod(ExportEnrolleesController::class, 'formatRowsForOutput');
        $rows = [['AbC123', 'JaNe', 'MiXeD'], ['xYz', 'JOHN', 'Other']];
        $columns = ['employee_id', 'first_name', 'billing__emp_no'];
        $metadata = ['billing__emp_no', null];
        $controller = new ExportEnrolleesController();

        $this->assertSame([['AbC123', 'jane', 'MiXeD'], ['xYz', 'john', 'other']],
            $method->invoke($controller, $rows, $columns, 'ORIGINAL', true, $metadata));
        $this->assertSame([['ABC123', 'jane', 'MIXED'], ['XYZ', 'john', 'other']],
            $method->invoke($controller, $rows, $columns, 'UPPERCASE', true, $metadata));
        $this->assertSame([['abc123', 'jane', 'mixed'], ['xyz', 'john', 'other']],
            $method->invoke($controller, $rows, $columns, 'LOWERCASE', true, $metadata));
    }

    public function test_billing_output_formats_only_identified_employee_id_columns(): void
    {
        $record = new BillingRecord([
            'employee_id_column_key' => 'employee_no',
            'row_data' => ['employee_no' => 'AbC123', 'name' => 'JaNe'],
        ]);
        $method = new \ReflectionMethod(BillingController::class, 'formatBillingRecordOutput');
        $result = $method->invoke(new BillingController(), $record, 'ORIGINAL', true);
        $this->assertSame(['employee_no' => 'AbC123', 'name' => 'jane'], $result->row_data);

        $reportsMethod = new \ReflectionMethod(BillingController::class, 'formatReportsOutput');
        $reports = [
            'recon_report_1' => [['employee_no' => 'AbC123', 'name' => 'JaNe']],
            'recon_report_2' => [['employee_id' => 'xYz', 'employee_no' => 'Other']],
            'recon_report_3' => [],
        ];
        $result = $reportsMethod->invoke(new BillingController(), $reports, ['employee_no'], 'UPPERCASE', true);
        $this->assertSame('ABC123', $result['recon_report_1'][0]['employee_no']);
        $this->assertSame('jane', $result['recon_report_1'][0]['name']);
        $this->assertSame('XYZ', $result['recon_report_2'][0]['employee_id']);
        $this->assertSame('other', $result['recon_report_2'][0]['employee_no']);
    }

    public function test_billing_import_stores_original_id_and_formats_retrieved_records(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->boolean('with_lowercase_output')->default(false);
            $table->string('employee_id_case')->default('ORIGINAL');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('cm_billing_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('enrollment_id');
            $table->string('billing_type');
            $table->unsignedInteger('billing_month')->nullable();
            $table->unsignedInteger('billing_year')->nullable();
            $table->unsignedInteger('principal_id')->nullable();
            $table->unsignedInteger('dependent_id')->nullable();
            $table->string('source_file_name')->nullable();
            $table->string('sheet_name')->nullable();
            $table->unsignedInteger('source_row_number');
            $table->json('column_names');
            $table->json('row_data');
            $table->unsignedInteger('imported_by_user_id')->nullable();
            $table->timestamps();
        });
        $migration = require base_path('Modules/ClientMasterlist/Database/migrations/2026_12_14_000001_add_employee_id_column_key_to_cm_billing_records_table.php');
        $migration->up();
        DB::table('cm_enrollment')->insert(['id' => 1, 'with_lowercase_output' => true, 'employee_id_case' => 'UPPERCASE']);

        $controller = new BillingController();
        $request = Request::create('/billing/import', 'POST', [
            'enrollment_id' => 1,
            'billing_type' => 'credit_memo',
            'employee_id_column_key' => 'employee_no',
            'columns' => [['key' => 'employee_no', 'label' => 'Employee No'], ['key' => 'name', 'label' => 'Name']],
            'rows' => [['source_row_number' => 2, 'row_data' => ['employee_no' => 'AbC123', 'name' => 'JaNe']]],
        ]);
        $imported = $controller->store($request)->getData(true);
        $this->assertSame('ABC123', $imported['records'][0]['row_data']['employee_no']);
        $this->assertSame('AbC123', BillingRecord::firstOrFail()->row_data['employee_no']);
        DB::table('cm_enrollment')->where('id', 1)->update(['employee_id_case' => 'ORIGINAL']);
        $result = $controller->index(Request::create('/billing', 'GET', ['enrollment_id' => 1]))->getData(true);
        $this->assertSame('AbC123', $result[0]['row_data']['employee_no']);
        $this->assertSame('jane', $result[0]['row_data']['name']);
    }
}
