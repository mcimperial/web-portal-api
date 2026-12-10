<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientThirdParty\App\Http\Controllers\EnrollmentApiController;
use Modules\ClientThirdParty\App\Models\ApiCredential;
use Tests\TestCase;

class ThirdPartyPrincipalUpdatePayloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cm_enrollment', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('insurance_provider_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('cm_principal', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->string('employee_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('phone1');
            $table->softDeletes();
            $table->timestamps();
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
        });

        foreach (['Allowed A', 'Allowed B', 'Restricted'] as $index => $title) {
            DB::table('cm_enrollment')->insert(['id' => $index + 1, 'title' => $title]);
            DB::table('cm_principal')->insert([
                'id' => $index + 1,
                'enrollment_id' => $index + 1,
                'employee_id' => 'EMP-1001',
                'first_name' => 'ORIGINAL',
                'last_name' => 'PRESERVED',
                'phone1' => '09170000000',
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach (['cm_health_insurance', 'cm_dependent', 'cm_principal', 'cm_enrollment'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_update_accepts_id_in_path_body_or_both_and_respects_enrollment_scope(): void
    {
        foreach (['path', 'body', 'both', 'batch'] as $mode) {
            DB::table('cm_principal')->update(['first_name' => 'ORIGINAL']);
            $payload = ['first_name' => 'JOHNATHAN', 'phone1' => '', 'last_name' => null];
            if ($mode !== 'path') {
                $payload['employee_id'] = 'EMP-1001';
            }
            if ($mode === 'batch') {
                $payload = ['data' => [$payload]];
            }

            $pathId = in_array($mode, ['path', 'both'], true) ? 'EMP-1001' : null;
            $request = $this->request($payload);
            $response = app(EnrollmentApiController::class)->updatePrincipal($request, $pathId);

            $this->assertSame(200, $response->getStatusCode(), $mode);
            $this->assertSame(2, $response->getData(true)['summary']['succeeded'], $mode);
            $this->assertSame(['JOHNATHAN', 'JOHNATHAN', 'ORIGINAL'], DB::table('cm_principal')->orderBy('id')->pluck('first_name')->all(), $mode);
            $this->assertSame(['PRESERVED'], DB::table('cm_principal')->distinct()->pluck('last_name')->all(), $mode);
            $this->assertSame(['09170000000'], DB::table('cm_principal')->distinct()->pluck('phone1')->all(), $mode);
        }
    }

    public function test_update_rejects_missing_id_in_both_locations(): void
    {
        $response = app(EnrollmentApiController::class)->updatePrincipal($this->request(['first_name' => 'JOHNATHAN']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Principal employee_id is required in the URL or payload.', $response->getData(true)['message']);
        $this->assertSame(['ORIGINAL'], DB::table('cm_principal')->distinct()->pluck('first_name')->all());
    }

    public function test_unparsed_raw_json_returns_content_type_error_without_updating(): void
    {
        $request = Request::create('/api/v1/third-party/principals/EMP-1001', 'PUT', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], '{"employee_id":"EMP-1001","first_name":"JOHNATHAN"}');

        try {
            app(EnrollmentApiController::class)->updatePrincipal($request, 'EMP-1001');
            $this->fail('Expected an unsupported Content-Type response.');
        } catch (HttpResponseException $e) {
            $this->assertSame(415, $e->getResponse()->getStatusCode());
            $body = json_decode($e->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Content-Type: application/json', $body['message']);
        }

        $this->assertSame(['ORIGINAL'], DB::table('cm_principal')->distinct()->pluck('first_name')->all());
    }

    public function test_malformed_json_is_rejected_without_updating(): void
    {
        $request = Request::create('/api/v1/third-party/principals/EMP-1001', 'PUT', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], '{"first_name":');

        try {
            app(EnrollmentApiController::class)->updatePrincipal($request, 'EMP-1001');
            $this->fail('Expected an invalid JSON response.');
        } catch (HttpResponseException $e) {
            $this->assertSame(400, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(['ORIGINAL'], DB::table('cm_principal')->distinct()->pluck('first_name')->all());
    }

    private function request(array $payload): Request
    {
        $request = Request::create('/api/v1/third-party/principals', 'PUT', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($payload));
        $request->attributes->set('api_credential', new ApiCredential([
            'params' => ['enrollment_titles' => ['Allowed A', 'Allowed B']],
        ]));

        return $request;
    }
}
