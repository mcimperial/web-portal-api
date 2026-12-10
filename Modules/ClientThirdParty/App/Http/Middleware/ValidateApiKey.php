<?php

namespace Modules\ClientThirdParty\App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\ClientThirdParty\App\Models\ApiCredential;
use Modules\ClientThirdParty\App\Models\ApiUsageLog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ValidateApiKey
{
    /**
     * Handle an incoming request.
     *
     * Reads the API key from the `X-API-Key` request header and validates it
     * against the ct_api_credentials table.
     *
     * Optionally pass a required permission string via the middleware parameter:
     *   Route::middleware('api.key:enrollment:read')
     */
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $apiKey = $request->header('X-API-Key');

        if (empty($apiKey)) {
            $this->logUsageAttempt($request, null, null, 401, 'failed', 'missing_api_key');
            return response()->json([
                'success' => false,
                'message' => 'Missing API key. Provide it in the X-API-Key header.',
            ], 401);
        }

        /** @var ApiCredential|null $credential */
        $credential = ApiCredential::where('api_key', $apiKey)->first();

        if (!$credential) {
            $this->logUsageAttempt($request, null, $apiKey, 401, 'failed', 'invalid_api_key');
            return response()->json([
                'success' => false,
                'message' => 'Invalid API key.',
            ], 401);
        }

        if (!$credential->isValid()) {
            $this->logUsageAttempt($request, $credential, $apiKey, 403, 'failed', 'inactive_or_expired_key');
            return response()->json([
                'success' => false,
                'message' => 'API key is inactive or expired.',
            ], 403);
        }

        // IP whitelist check
        if (!$credential->allowsIp($request->ip())) {
            $this->logUsageAttempt($request, $credential, $apiKey, 403, 'failed', 'ip_not_allowed');
            return response()->json([
                'success' => false,
                'message' => 'Access from your IP address is not permitted.',
            ], 403);
        }

        // Permission check (if the middleware was given a required permission)
        if ($permission && !$credential->hasPermission($permission)) {
            $this->logUsageAttempt($request, $credential, $apiKey, 403, 'failed', 'missing_permission:' . $permission);
            return response()->json([
                'success' => false,
                'message' => "API key does not have the required permission: {$permission}",
            ], 403);
        }

        $usageLog = $this->logUsageAttempt(
            $request,
            $credential,
            $apiKey,
            null,
            'failed',
            'request_in_progress'
        );

        try {
            $credential->recordUsage();
            $request->attributes->set('api_credential', $credential);

            $response = $next($request);
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
        } catch (Throwable $e) {
            $this->finalizeUsageLog(
                $usageLog,
                500,
                'failed',
                'unhandled_exception',
                ['exception' => $e::class]
            );

            throw $e;
        }

        $responseLog = $this->responseLogDetails($response);

        $this->finalizeUsageLog(
            $usageLog,
            $response->getStatusCode(),
            $responseLog['status'],
            $responseLog['failure_reason'],
            ['response' => $responseLog['metadata']]
        );

        return $response;
    }

    private function logUsageAttempt(
        Request $request,
        ?ApiCredential $credential,
        ?string $apiKey,
        ?int $responseStatus,
        string $status,
        ?string $failureReason,
        array $additionalMetadata = []
    ): ApiUsageLog {
        try {
            $route = $request->route();
            $routeName = $route?->getName();
            $process = $routeName ?: $request->path();

            return ApiUsageLog::create([
                'api_credential_id' => $credential?->id,
                'api_key_last4' => $this->maskApiKey($apiKey),
                'process' => $process,
                'route_name' => $routeName,
                'method' => strtoupper($request->method()),
                'endpoint' => '/' . ltrim($request->path(), '/'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'response_status' => $responseStatus,
                'status' => $status,
                'failure_reason' => $failureReason,
                'metadata' => [
                    'request_uri' => '/' . ltrim($request->getRequestUri(), '/'),
                    'query_string' => (string) $request->server('QUERY_STRING', ''),
                    'query' => $request->query(),
                    'request_body' => $this->extractRequestBodyForLog($request),
                ] + $additionalMetadata,
            ]);
        } catch (Throwable $e) {
            Log::error('Failed to create third-party API usage log.', [
                'api_credential_id' => $credential?->id,
                'endpoint' => '/' . ltrim($request->path(), '/'),
                'method' => strtoupper($request->method()),
                'exception' => $e,
            ]);

            throw $e;
        }
    }

    private function finalizeUsageLog(
        ApiUsageLog $usageLog,
        int $responseStatus,
        string $status,
        ?string $failureReason,
        array $additionalMetadata = []
    ): void {
        try {
            $updated = $usageLog->update([
                'response_status' => $responseStatus,
                'status' => $status,
                'failure_reason' => $failureReason,
                'metadata' => array_merge($usageLog->metadata ?? [], $additionalMetadata),
            ]);

            if (!$updated) {
                Log::error('Third-party API usage log update returned false.', [
                    'api_usage_log_id' => $usageLog->id,
                    'response_status' => $responseStatus,
                ]);
            }
        } catch (Throwable $e) {
            Log::error('Failed to update third-party API usage log.', [
                'api_usage_log_id' => $usageLog->id,
                'response_status' => $responseStatus,
                'exception' => $e,
            ]);
        }
    }

    private function extractResponseMetadata(Response $response): array
    {
        if (!$response instanceof JsonResponse) {
            return [];
        }

        $body = $response->getData(true);
        if (!is_array($body)) {
            return [];
        }

        $metadata = [];
        if (array_key_exists('success', $body)) {
            $metadata['success'] = $body['success'];
        }
        if (isset($body['summary']) && is_array($body['summary'])) {
            $metadata['summary'] = $body['summary'];
        }
        if (isset($body['errors']) && is_array($body['errors'])) {
            $metadata['error_count'] = count($body['errors']);
        }

        return $metadata;
    }

    private function responseLogDetails(Response $response): array
    {
        $statusCode = $response->getStatusCode();
        $metadata = $this->extractResponseMetadata($response);
        $hasItemFailures = (int) ($metadata['summary']['failed'] ?? 0) > 0;
        $isPartialFailure = $statusCode === 207 || $hasItemFailures;

        return [
            'status' => $statusCode >= 400 || $isPartialFailure ? 'failed' : 'success',
            'failure_reason' => $isPartialFailure
                ? 'partial_item_failures'
                : ($statusCode >= 400 ? 'downstream_error' : null),
            'metadata' => $metadata,
        ];
    }

    private function extractRequestBodyForLog(Request $request)
    {
        $method = strtoupper($request->method());

        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return null;
        }

        $payload = $request->all();
        if ($payload === [] || $payload === null) {
            return null;
        }

        return $this->sanitizeLogValue($payload);
    }

    private function sanitizeLogValue($value)
    {
        if ($value instanceof UploadedFile) {
            return [
                'file_name' => $value->getClientOriginalName(),
                'mime_type' => $value->getClientMimeType(),
                'size' => $value->getSize(),
            ];
        }

        if (is_array($value)) {
            $sanitized = [];

            foreach ($value as $key => $nestedValue) {
                if (is_string($key) && $this->isSensitiveKey($key)) {
                    $sanitized[$key] = '[REDACTED]';
                    continue;
                }

                $sanitized[$key] = $this->sanitizeLogValue($nestedValue);
            }

            return $sanitized;
        }

        if (is_object($value)) {
            if (method_exists($value, 'toArray')) {
                return $this->sanitizeLogValue($value->toArray());
            }

            if ($value instanceof \JsonSerializable) {
                return $this->sanitizeLogValue($value->jsonSerialize());
            }

            return (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return $value;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (['password', 'secret', 'token', 'api_key', 'authorization'] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function maskApiKey(?string $apiKey): ?string
    {
        if (!$apiKey) {
            return null;
        }

        $suffix = substr($apiKey, -4);

        return $suffix ? ('***' . $suffix) : null;
    }
}
