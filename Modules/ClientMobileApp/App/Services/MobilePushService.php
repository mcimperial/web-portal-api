<?php

namespace Modules\ClientMobileApp\App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\ClientMobileApp\App\Models\MobileDeviceToken;
use RuntimeException;
use Throwable;

/**
 * Delivers push messages: Android tokens via FCM HTTP v1, iOS (APNs) tokens via APNs token auth.
 * Tokens rejected as invalid/unregistered by either provider are deleted.
 */
class MobilePushService
{
    private const CONCURRENCY = 50;

    /**
     * @param  iterable<array{id:int, token:string, platform:string, badge?:int|null}>  $devices
     * @param  array<string, mixed>  $data
     * @return array{sent:int, failed:int}
     */
    public function send(iterable $devices, string $title, string $body, array $data = []): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        $byPlatform = ['android' => [], 'ios' => []];
        foreach ($devices as $device) {
            if (isset($byPlatform[$device['platform']])) {
                $byPlatform[$device['platform']][] = $device;
            }
        }

        foreach (['android' => 'sendFcm', 'ios' => 'sendApns'] as $platform => $method) {
            foreach (array_chunk($byPlatform[$platform], self::CONCURRENCY) as $chunk) {
                try {
                    $outcome = $this->{$method}($chunk, $title, $body, $data);
                } catch (Throwable $exception) {
                    report($exception);
                    $outcome = ['sent' => 0, 'failed' => count($chunk)];
                }
                $result['sent'] += $outcome['sent'];
                $result['failed'] += $outcome['failed'];
            }
        }

        return $result;
    }

    public function fcmConfigured(): bool
    {
        return $this->fcmCredentials() !== null;
    }

    public function apnsConfigured(): bool
    {
        return filled(config('services.apns.key_id'))
            && filled(config('services.apns.team_id'))
            && filled(config('services.apns.bundle_id'))
            && $this->apnsPrivateKey() !== null;
    }

    private function sendFcm(array $devices, string $title, string $body, array $data): array
    {
        $credentials = $this->fcmCredentials();
        if ($credentials === null) {
            Log::info('FCM is not configured; skipped Android push delivery.', ['devices' => count($devices), 'reason' => $this->fcmProblem()]);

            return ['sent' => 0, 'failed' => count($devices)];
        }

        $accessToken = $this->fcmAccessToken($credentials);
        $url = "https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send";
        $stringData = array_map(
            fn ($value) => is_scalar($value) ? (string) $value : json_encode($value),
            array_filter([...$data, 'title' => $title, 'body' => $body], fn ($value) => $value !== null)
        );

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $device) => $pool->as((string) $device['id'])
                ->withToken($accessToken)
                ->timeout(15)
                ->post($url, ['message' => [
                    'token' => $device['token'],
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => $stringData,
                    'android' => [
                        'priority' => 'high',
                        'notification' => array_filter([
                            'channel_id' => config('services.fcm.channel_id', 'llibi_default'),
                            'sound' => 'default',
                            'notification_count' => $device['badge'] ?? null,
                        ], fn ($value) => $value !== null),
                    ],
                ]]),
            $devices
        ));

        return $this->collect($responses, function (Response $response): bool {
            $errorCodes = collect($response->json('error.details', []))->pluck('errorCode')->filter()->all();

            return $response->status() === 404
                || in_array('UNREGISTERED', $errorCodes, true)
                || ($response->status() === 400 && str_contains((string) $response->json('error.message'), 'registration token'));
        });
    }

    private function sendApns(array $devices, string $title, string $body, array $data): array
    {
        if (! $this->apnsConfigured()) {
            Log::info('APNs is not configured; skipped iOS push delivery.', ['devices' => count($devices), 'reason' => $this->apnsProblem()]);

            return ['sent' => 0, 'failed' => count($devices)];
        }

        $host = config('services.apns.production') ? 'https://api.push.apple.com' : 'https://api.sandbox.push.apple.com';
        $jwt = $this->apnsJwt();
        $custom = array_filter($data, fn ($value) => $value !== null);

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $device) => $pool->as((string) $device['id'])
                ->withOptions(['version' => 2.0])
                ->withHeaders([
                    'authorization' => "bearer {$jwt}",
                    'apns-topic' => config('services.apns.bundle_id'),
                    'apns-push-type' => 'alert',
                    'apns-priority' => '10',
                ])
                ->timeout(15)
                ->post("{$host}/3/device/{$device['token']}", [
                    ...$custom,
                    'aps' => array_filter([
                        'alert' => ['title' => $title, 'body' => $body],
                        'sound' => 'default',
                        'badge' => $device['badge'] ?? null,
                        'thread-id' => $data['type'] ?? null,
                    ], fn ($value) => $value !== null),
                ]),
            $devices
        ));

        return $this->collect($responses, fn (Response $response): bool => $response->status() === 410
            || in_array($response->json('reason'), ['BadDeviceToken', 'DeviceTokenNotForTopic', 'Unregistered'], true));
    }

    /**
     * @param  array<string, Response|Throwable>  $responses
     */
    private function collect(array $responses, callable $isInvalidToken): array
    {
        $sent = 0;
        $invalidIds = [];
        foreach ($responses as $deviceId => $response) {
            if ($response instanceof Response && $response->successful()) {
                $sent++;
            } elseif ($response instanceof Response) {
                if ($isInvalidToken($response)) {
                    $invalidIds[] = (int) $deviceId;
                } else {
                    Log::warning('Push delivery failed.', ['device_id' => $deviceId, 'status' => $response->status(), 'body' => $response->body()]);
                }
            } else {
                Log::warning('Push delivery failed.', ['device_id' => $deviceId, 'error' => $response->getMessage()]);
            }
        }

        if ($invalidIds !== []) {
            MobileDeviceToken::whereKey($invalidIds)->delete();
        }

        return ['sent' => $sent, 'failed' => count($responses) - $sent];
    }

    /** Explains why FCM is unavailable, for the "not configured" log line. */
    public function fcmProblem(): ?string
    {
        $raw = config('services.fcm.credentials');
        if (blank($raw)) {
            return 'services.fcm.credentials is empty (FCM_CREDENTIALS missing, or config cache is stale)';
        }
        if (! str_starts_with(ltrim($raw), '{')) {
            $path = str_starts_with($raw, '/') ? $raw : base_path($raw);
            if (! is_file($path)) {
                return "credentials file not found: {$path}";
            }
            if (! is_readable($path)) {
                return "credentials file not readable by the PHP user: {$path}";
            }
        }

        return $this->fcmCredentials() === null ? 'credentials JSON is invalid or missing client_email/private_key' : null;
    }

    /** Explains why APNs is unavailable, for the "not configured" log line. */
    public function apnsProblem(): ?string
    {
        foreach (['key_id' => 'APNS_KEY_ID', 'team_id' => 'APNS_TEAM_ID', 'bundle_id' => 'APNS_BUNDLE_ID', 'private_key' => 'APNS_PRIVATE_KEY'] as $key => $env) {
            if (blank(config("services.apns.{$key}"))) {
                return "services.apns.{$key} is empty ({$env} missing, or config cache is stale)";
            }
        }
        $key = config('services.apns.private_key');
        if (! str_contains($key, 'BEGIN PRIVATE KEY')) {
            $path = str_starts_with($key, '/') ? $key : base_path($key);
            if (! is_file($path)) {
                return "private key file not found: {$path}";
            }
            if (! is_readable($path)) {
                return "private key file not readable by the PHP user: {$path}";
            }
        }

        return null;
    }

    /**
     * @return array{project_id:string, client_email:string, private_key:string, token_uri:string}|null
     */
    private function fcmCredentials(): ?array
    {
        $raw = config('services.fcm.credentials');
        if (blank($raw)) {
            return null;
        }
        if (! str_starts_with(ltrim($raw), '{')) {
            $path = str_starts_with($raw, '/') ? $raw : base_path($raw);
            $raw = is_readable($path) ? file_get_contents($path) : null;
        }
        $json = $raw ? json_decode($raw, true) : null;
        if (! is_array($json) || blank($json['client_email'] ?? null) || blank($json['private_key'] ?? null)) {
            return null;
        }

        return [
            'project_id' => config('services.fcm.project_id') ?: ($json['project_id'] ?? ''),
            'client_email' => $json['client_email'],
            'private_key' => $json['private_key'],
            'token_uri' => $json['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        ];
    }

    private function fcmAccessToken(array $credentials): string
    {
        return Cache::remember('mobile_push.fcm_access_token.'.md5($credentials['client_email']), now()->addMinutes(50), function () use ($credentials) {
            $now = time();
            $assertion = $this->jwt(
                ['alg' => 'RS256', 'typ' => 'JWT'],
                [
                    'iss' => $credentials['client_email'],
                    'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                    'aud' => $credentials['token_uri'],
                    'iat' => $now,
                    'exp' => $now + 3600,
                ],
                $credentials['private_key'],
                false
            );
            $token = Http::asForm()->timeout(15)->post($credentials['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ])->throw()->json('access_token');

            if (! is_string($token) || $token === '') {
                throw new RuntimeException('FCM OAuth token response did not contain an access token.');
            }

            return $token;
        });
    }

    private function apnsPrivateKey(): ?string
    {
        $key = config('services.apns.private_key');
        if (blank($key)) {
            return null;
        }
        if (str_contains($key, 'BEGIN PRIVATE KEY')) {
            return str_replace('\n', "\n", $key);
        }
        $path = str_starts_with($key, '/') ? $key : base_path($key);

        return is_readable($path) ? file_get_contents($path) : null;
    }

    private function apnsJwt(): string
    {
        // Apple rejects tokens older than an hour and throttles refreshes more often than every 20 minutes.
        return Cache::remember('mobile_push.apns_jwt.'.config('services.apns.key_id'), now()->addMinutes(45), fn () => $this->jwt(
            ['alg' => 'ES256', 'kid' => config('services.apns.key_id')],
            ['iss' => config('services.apns.team_id'), 'iat' => time()],
            $this->apnsPrivateKey(),
            true
        ));
    }

    private function jwt(array $header, array $claims, string $privateKey, bool $ecdsa): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $input = $encode(json_encode($header)).'.'.$encode(json_encode($claims));
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign push provider JWT; check the configured private key.');
        }

        return $input.'.'.$encode($ecdsa ? self::derToRawSignature($signature) : $signature);
    }

    /**
     * OpenSSL returns ECDSA signatures DER-encoded; JWS ES256 requires raw r||s (64 bytes).
     */
    public static function derToRawSignature(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $integer = substr($der, $offset + 2, $length);
            $offset += 2 + $length;
            $raw .= str_pad(ltrim($integer, "\x00"), 32, "\x00", STR_PAD_LEFT);
        }

        return $raw;
    }
}
