<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientThirdParty\App\Http\Controllers\EnrollmentApiController;
use Tests\TestCase;

class ThirdPartyEnrollmentStatusResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->softDeletes();
        });
        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->string('employee_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('enrollment_status')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_dependent', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('principal_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('enrollment_status')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('principal_id')->nullable();
            $table->unsignedBigInteger('dependent_id')->nullable();
            $table->string('certificate_number')->nullable();
            $table->decimal('premium', 10, 2)->nullable();
        });

        DB::table('cm_enrollment')->insert(['id' => 1, 'title' => 'Test Enrollment']);
    }

    protected function tearDown(): void
    {
        foreach (['cm_health_insurance', 'cm_dependent', 'cm_principal', 'cm_enrollment'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_principal_get_responses_map_statuses_and_leave_other_values_unchanged(): void
    {
        $statusMap = [
            'PENDING' => 'Pending Employee',
            'SUBMITTED-PERSONAL-INFORMATION' => 'Pending Employee',
            'SUBMITTED' => 'Pending HMO',
            'FOR-APPROVAL' => 'Pending HMO',
            'APPROVED' => 'APPROVED',
            'DECLINED' => 'Waived',
            'RESIGNED' => 'RESIGNED',
        ];

        $id = 1;
        foreach ($statusMap as $status => $expected) {
            DB::table('cm_principal')->insert([
                'id' => $id,
                'enrollment_id' => 1,
                'employee_id' => "EMP-{$status}",
                'first_name' => 'Test',
                'last_name' => "Person {$status}",
                'enrollment_status' => $status,
            ]);
            $id++;
        }

        DB::table('cm_dependent')->insert([
            'principal_id' => 1,
            'first_name' => 'Dependent',
            'last_name' => 'Person',
            'enrollment_status' => 'FOR-APPROVAL',
        ]);

        $controller = app(EnrollmentApiController::class);
        $listResponse = $controller->listPrincipals(Request::create('/api/v1/third-party/principals', 'GET'));
        $this->assertSame(200, $listResponse->getStatusCode());

        $principals = collect($listResponse->getData(true)['data'])
            ->flatMap(fn (array $group) => $group['principals'])
            ->keyBy('employee_id');

        foreach ($statusMap as $status => $expected) {
            $this->assertSame($expected, $principals["EMP-{$status}"]['enrollment_status']);
        }
        $this->assertSame('Pending HMO', $principals['EMP-PENDING']['dependents'][0]['enrollment_status']);

        $showResponse = $controller->showPrincipal(Request::create(
            '/api/v1/third-party/principals/read',
            'GET',
            ['employee_id' => 'EMP-DECLINED']
        ));
        $this->assertSame(200, $showResponse->getStatusCode());
        $this->assertSame('Waived', $showResponse->getData(true)['data']['enrollment_status']);
    }
}
