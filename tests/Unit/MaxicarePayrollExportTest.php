<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\ClientMasterlist\App\Http\Controllers\ExportEnrolleesController;
use Modules\ClientMasterlist\App\Services\Enrollments\EnrollmentAccessService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MaxicarePayrollExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('cm_insurance_provider', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title');
        });
        Schema::create('cm_enrollment', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('insurance_provider_id');
            $table->string('export_type')->nullable();
            $table->text('export_compare_configuration')->nullable();
            $table->boolean('with_lowercase_output')->default(false);
            $table->string('employee_id_case')->default('ORIGINAL');
            $table->softDeletes();
        });
        Schema::create('cm_principal', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('enrollment_id');
            $table->string('first_name');
            $table->string('employee_id')->nullable();
            $table->string('status');
            $table->string('enrollment_status');
            $table->date('employment_end_date')->nullable();
            $table->date('temp_end_date')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_dependent', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('principal_id');
            $table->string('first_name');
            $table->string('employee_id')->nullable();
            $table->string('status');
            $table->string('enrollment_status');
            $table->softDeletes();
        });
        Schema::create('cm_health_insurance', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('principal_id')->nullable();
            $table->unsignedInteger('dependent_id')->nullable();
            $table->string('certificate_number')->nullable();
            $table->date('coverage_start_date')->nullable();
            $table->date('coverage_end_date')->nullable();
        });
        Schema::create('cm_principal_unmapped_columns', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('principal_id');
        });
        Schema::create('cm_attachment', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('dependent_id')->nullable();
            $table->string('attachment_for')->nullable();
            $table->timestamps();
        });

        DB::table('cm_insurance_provider')->insert(['id' => 1, 'title' => 'MAXICARE']);
        DB::table('cm_enrollment')->insert(['id' => 1, 'insurance_provider_id' => 1, 'export_type' => 'MAXI-SCVP']);
        $access = $this->createMock(EnrollmentAccessService::class);
        $access->method('hasAccess')->willReturn(true);
        $this->app->instance(EnrollmentAccessService::class, $access);
    }

    private function addPerson(int $id, array $person = [], array $insurance = [], ?int $principalId = null): void
    {
        $dependent = $principalId !== null;
        DB::table($dependent ? 'cm_dependent' : 'cm_principal')->insert(array_merge([
            'id' => $id,
            $dependent ? 'principal_id' : 'enrollment_id' => $principalId ?? 1,
            'first_name' => ($dependent ? 'Dependent' : 'Principal') . $id,
            'status' => 'ACTIVE',
            'enrollment_status' => 'APPROVED',
        ], $person));
        DB::table('cm_health_insurance')->insert(array_merge([
            $dependent ? 'dependent_id' : 'principal_id' => $id,
            'certificate_number' => 'CERT-' . $id,
            'coverage_start_date' => '2026-12-01',
            'coverage_end_date' => null,
        ], $insurance));
    }

    private function request(array $overrides = [], bool $authorized = true): Request
    {
        $request = Request::create('/api/v1/enrollees/export', 'GET', array_merge([
            'enrollment_id' => 1,
            'payroll_month' => '2026-12',
            'columns' => ['first_name'],
            'with_dependents' => '1',
        ], $overrides));
        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn($authorized);
        $user->method('hasPermission')->willReturn(false);
        $request->setUserResolver(fn () => $user);
        return $request;
    }

    private function csv(array $overrides = []): array
    {
        $response = (new ExportEnrolleesController())->exportEnrollees($this->request($overrides));
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $response->getContent());
        return array_map('str_getcsv', array_filter(explode("\r\n", $csv), 'strlen'));
    }

    public function test_payroll_filters_principals_and_dependents_and_keeps_exact_columns(): void
    {
        DB::table('cm_enrollment')->where('id', 1)->update([
            'export_compare_configuration' => 'COL=plan{VAL:DEFAULT}',
        ]);
        $this->addPerson(1);
        $this->addPerson(2, [], ['coverage_start_date' => '2026-11-30', 'coverage_end_date' => '2026-12-02']);
        $this->addPerson(3, [], ['coverage_start_date' => '2026-12-02']);
        $this->addPerson(4, [], ['coverage_end_date' => '2026-12-01']);
        $this->addPerson(5, [], ['coverage_end_date' => '2026-11-30']);
        $this->addPerson(6, [], ['certificate_number' => '  ']);
        $this->addPerson(7, [], ['certificate_number' => null]);
        $this->addPerson(8, [], ['coverage_start_date' => null]);
        $this->addPerson(9, ['enrollment_status' => 'PENDING']);
        $this->addPerson(10, ['status' => 'INACTIVE']);
        $this->addPerson(11, ['deleted_at' => '2026-11-01 00:00:00']);
        $this->addPerson(21, [], [], 1);
        $this->addPerson(22, ['enrollment_status' => 'PENDING'], [], 1);
        $this->addPerson(23, [], ['coverage_end_date' => '2026-12-01'], 1);
        $this->addPerson(24, ['status' => 'INACTIVE'], [], 1);
        $this->addPerson(25, ['deleted_at' => '2026-11-01 00:00:00'], [], 1);
        $this->addPerson(26, [], [], 9);
        $this->addPerson(27, [], ['certificate_number' => null], 1);
        $this->addPerson(28, [], ['coverage_start_date' => '2026-12-02'], 1);

        $rows = $this->csv([
            'export_enrollment_type' => 'RENEWAL',
            'enrollment_status' => 'PENDING',
            'date_from' => '2030-01-01',
            'include_billing_columns' => '1',
        ]);
        $this->assertSame([['First Name'], ['Principal1'], ['Dependent21'], ['Principal2']], $rows);
        $this->assertSame([['First Name'], ['Principal1'], ['Principal2']], $this->csv(['with_dependents' => '0']));
    }

    public function test_future_end_dates_exclude_principals_and_dependents_from_exports(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-14');
        try {
            $this->addPerson(1, ['employment_end_date' => '2026-12-15']);
            $this->addPerson(2, ['temp_end_date' => '2026-12-15']);
            $this->addPerson(3, ['employment_end_date' => '2026-12-14']);
            $this->addPerson(4, ['employment_end_date' => '2026-12-15', 'temp_end_date' => '2026-12-13']);
            $this->addPerson(21, [], [], 1);
            $this->addPerson(31, [], [], 3);

            $this->assertSame([['First Name'], ['Principal3'], ['Dependent31']], $this->csv());
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_normal_export_still_adds_required_columns(): void
    {
        DB::table('cm_enrollment')->where('id', 1)->update(['export_type' => 'DEFAULT']);
        $this->addPerson(1);
        $request = $this->request(['payroll_month' => null, 'with_dependents' => '0']);
        $request->query->remove('payroll_month');
        $response = (new ExportEnrolleesController())->exportEnrollees($request);
        $header = explode("\r\n", preg_replace('/^\xEF\xBB\xBF/', '', $response->getContent()))[0];
        $this->assertSame(['First Name', 'Effective Date', 'Enrollment Status', 'Relation'], str_getcsv($header));
    }

    public function test_payroll_export_uses_employee_id_case_independently_of_lowercase_text(): void
    {
        $this->addPerson(1, ['employee_id' => 'AbC123', 'first_name' => 'Jane']);
        DB::table('cm_enrollment')->where('id', 1)->update(['with_lowercase_output' => true]);
        foreach (['ORIGINAL' => 'AbC123', 'UPPERCASE' => 'ABC123', 'LOWERCASE' => 'abc123'] as $case => $expected) {
            DB::table('cm_enrollment')->where('id', 1)->update(['employee_id_case' => $case]);
            $this->assertSame(
                [['Employee ID', 'First Name'], [$expected, 'jane']],
                $this->csv(['columns' => ['employee_id', 'first_name'], 'with_dependents' => '0'])
            );
        }
    }

    public function test_invalid_month_or_columns_are_rejected(): void
    {
        foreach ([
            ['payroll_month' => '2026-13'],
            ['payroll_month' => ''],
            ['columns' => []],
            ['columns' => ['unmapped_columns']],
            ['for_attachment' => '1'],
        ] as $invalid) {
            try {
                (new ExportEnrolleesController())->exportEnrollees($this->request($invalid));
                $this->fail('Invalid payroll input was accepted.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_payroll_requires_legacy_permission_and_supported_provider(): void
    {
        try {
            (new ExportEnrolleesController())->exportEnrollees($this->request([], false));
            $this->fail('Legacy permission was not enforced.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        DB::table('cm_insurance_provider')->where('id', 1)->update(['title' => 'OTHER']);
        try {
            (new ExportEnrolleesController())->exportEnrollees($this->request());
            $this->fail('Unsupported provider was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_philcare_uses_the_same_payroll_eligibility_rules(): void
    {
        DB::table('cm_insurance_provider')->where('id', 1)->update(['title' => ' philcare ']);
        $this->addPerson(1);
        $this->addPerson(2, [], ['coverage_end_date' => '2026-12-01']);
        $this->addPerson(3, [], [], 1);
        $this->addPerson(4, [], ['certificate_number' => null], 1);
        $this->assertSame([['First Name'], ['Principal1'], ['Dependent3']], $this->csv());
    }

    public function test_payroll_requires_enrollment_access(): void
    {
        $access = $this->createMock(EnrollmentAccessService::class);
        $access->method('hasAccess')->willReturn(false);
        $this->app->instance(EnrollmentAccessService::class, $access);
        try {
            (new ExportEnrolleesController())->exportEnrollees($this->request());
            $this->fail('Enrollment access was not enforced.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_legacy_permission_allows_payroll_for_non_admins(): void
    {
        $this->addPerson(1);
        $request = $this->request();
        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('hasPermission')->with('self-enrollment.enrollees.export-legacy')->willReturn(true);
        $request->setUserResolver(fn () => $user);
        $response = (new ExportEnrolleesController())->exportEnrollees($request);
        $this->assertStringContainsString('"Principal1"', $response->getContent());
    }
}
