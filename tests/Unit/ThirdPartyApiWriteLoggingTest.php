<?php

namespace Tests\Unit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientThirdParty\App\Http\Controllers\EnrollmentApiController;
use Modules\ClientThirdParty\App\Http\Middleware\ValidateApiKey;
use Modules\ClientThirdParty\App\Models\ApiUsageLog;
use ReflectionMethod;
use Tests\TestCase;

class ThirdPartyApiWriteLoggingTest extends TestCase
{
    protected function tearDown(): void
    {
        Schema::dropIfExists('ct_api_usage_logs');
        Schema::dropIfExists('ct_api_credentials');

        parent::tearDown();
    }

    public function test_single_update_fanout_returns_all_results_and_summary_counts(): void
    {
        $controller = app(EnrollmentApiController::class);
        $method = new ReflectionMethod($controller, 'buildWriteResponse');

        $response = $method->invoke($controller, 'Principal', 'updated', false, [
            ['enrollment' => ['title' => 'Enrollment A']],
            ['enrollment' => ['title' => 'Enrollment B']],
        ], [
            ['index' => 0, 'message' => 'One enrollment failed.'],
        ], 200);

        $this->assertSame(207, $response->getStatusCode());
        $this->assertSame([
            'total' => 3,
            'succeeded' => 2,
            'failed' => 1,
        ], $response->getData(true)['summary']);
        $this->assertCount(2, $response->getData(true)['data']);
    }

    public function test_usage_log_marks_partial_batch_response_as_failed(): void
    {
        $middleware = new ValidateApiKey();
        $method = new ReflectionMethod($middleware, 'responseLogDetails');
        $response = new JsonResponse([
            'success' => false,
            'summary' => [
                'total' => 3,
                'succeeded' => 2,
                'failed' => 1,
            ],
            'errors' => [['index' => 1]],
        ], 207);

        $details = $method->invoke($middleware, $response);

        $this->assertSame('failed', $details['status']);
        $this->assertSame('partial_item_failures', $details['failure_reason']);
        $this->assertSame(1, $details['metadata']['error_count']);
        $this->assertSame(2, $details['metadata']['summary']['succeeded']);
    }

    private function createUsageLogTables(): void
    {
        Schema::create('ct_api_credentials', function ($table): void {
            $table->id();
            $table->string('api_key', 64);
            $table->string('name')->nullable();
            $table->string('client_name')->nullable();
            $table->string('status');
            $table->json('permissions')->nullable();
            $table->json('allowed_ips')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('request_count')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('ct_api_usage_logs', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('api_credential_id')->nullable();
            $table->string('api_key_last4', 8)->nullable();
            $table->string('process')->nullable();
            $table->string('route_name')->nullable();
            $table->string('method', 12);
            $table->string('endpoint', 512);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('status')->default('success');
            $table->string('failure_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function test_authenticated_api_request_is_logged_before_processing_and_finalized(): void
    {
        $this->createUsageLogTables();
        $apiKey = 'ctpk_test_request_logging';
        DB::table('ct_api_credentials')->insert([
            'api_key' => $apiKey,
            'status' => 'ACTIVE',
            'permissions' => json_encode([]),
            'allowed_ips' => json_encode([]),
            'request_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $request = Request::create(
            '/api/v1/third-party/principals',
            'PUT',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_API_KEY' => $apiKey,
                'REMOTE_ADDR' => '127.0.0.1',
            ],
            json_encode(['employee_id' => 'EMP-1001', 'first_name' => 'Jane'])
        );

        $response = (new ValidateApiKey())->handle($request, function () {
            $this->assertSame(1, ApiUsageLog::count());
            $this->assertSame('request_in_progress', ApiUsageLog::first()->failure_reason);

            return new JsonResponse([
                'success' => true,
                'summary' => [
                    'total' => 1,
                    'succeeded' => 1,
                    'failed' => 0,
                ],
            ]);
        });

        $log = ApiUsageLog::firstOrFail();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $log->status);
        $this->assertSame(200, $log->response_status);
        $this->assertSame('EMP-1001', $log->metadata['request_body']['employee_id']);
        $this->assertSame(1, $log->metadata['response']['summary']['succeeded']);

        $failedRequest = Request::create(
            '/api/v1/third-party/principals',
            'PUT',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_API_KEY' => $apiKey,
                'REMOTE_ADDR' => '127.0.0.1',
            ],
            json_encode(['employee_id' => 'EMP-1002'])
        );

        try {
            (new ValidateApiKey())->handle($failedRequest, function () {
                throw new \RuntimeException('Controller failure');
            });
            $this->fail('Expected the endpoint exception to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Controller failure', $e->getMessage());
        }

        $failedLog = ApiUsageLog::orderByDesc('id')->firstOrFail();
        $this->assertSame('failed', $failedLog->status);
        $this->assertSame(500, $failedLog->response_status);
        $this->assertSame('unhandled_exception', $failedLog->failure_reason);

        $parsingResponse = (new ValidateApiKey())->handle($failedRequest, function () {
            throw new HttpResponseException(new JsonResponse([
                'success' => false,
                'message' => 'Unsupported request Content-Type.',
            ], 415));
        });

        $parsingLog = ApiUsageLog::orderByDesc('id')->firstOrFail();
        $this->assertSame(415, $parsingResponse->getStatusCode());
        $this->assertSame(415, $parsingLog->response_status);
        $this->assertSame('failed', $parsingLog->status);
    }

    public function test_all_usage_logs_include_unknown_and_deleted_credentials_with_pagination(): void
    {
        $this->createUsageLogTables();
        foreach ([1 => null, 2 => now()] as $id => $deletedAt) {
            DB::table('ct_api_credentials')->insert([
                'id' => $id,
                'api_key' => 'private-test-key-' . $id,
                'name' => 'Credential ' . $id,
                'status' => 'ACTIVE',
                'deleted_at' => $deletedAt,
            ]);
        }
        foreach ([1, 2, null] as $credentialId) {
            ApiUsageLog::create([
                'api_credential_id' => $credentialId,
                'method' => 'PUT',
                'endpoint' => '/api/v1/third-party/principals',
                'status' => 'failed',
                'metadata' => ['request_body' => ['first_name' => 'TEST']],
            ]);
        }

        $this->withoutMiddleware();
        $this->getJson('/api/v1/third-party/credentials/usage-logs?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('data.0.api_credential_id', null);

        $this->getJson('/api/v1/third-party/credentials/usage-logs?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('data.0.credential.name', 'Credential 2')
            ->assertJsonPath('data.0.metadata.request_body.first_name', 'TEST')
            ->assertJsonMissingPath('data.0.credential.api_key');

        $this->getJson('/api/v1/third-party/credentials/1/usage-logs')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.api_credential_id', 1);
    }
}
