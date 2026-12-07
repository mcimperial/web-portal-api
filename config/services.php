<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'sms' => [
        'enabled' => env('SMS_ENABLED', true),
        'url' => env('SMS_GATEWAY_URL', 'http://46.250.238.187/goip/sendsms/'),
        'username' => env('SMS_GATEWAY_USERNAME', 'root'),
        'password' => env('SMS_GATEWAY_PASSWORD', 'LACSONSMS'),
        'timeout' => env('SMS_GATEWAY_TIMEOUT', 20),
    ],

    'clientcare' => [
        'base_url' => env('CLIENTCARE_API_BASE_URL', 'https://clientcare-api.llibi.app/api/portal'),
        'callback_url' => env('CLIENTCARE_CALLBACK_URL', 'https://provider-api.llibi.app/api/corporate/callback'),
        'connect_timeout' => env('CLIENTCARE_CONNECT_TIMEOUT', 10),
        'timeout' => env('CLIENTCARE_API_TIMEOUT', 30),
    ],


    // Firebase Cloud Messaging (HTTP v1) for Android push. Credentials: service-account JSON path (absolute or relative to the app root) or raw JSON.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
        'project_id' => env('FCM_PROJECT_ID'),
        'channel_id' => env('FCM_ANDROID_CHANNEL_ID', 'llibi_default'),
    ],

    // Apple Push Notification service (token-based .p8 auth) for iOS push.
    'apns' => [
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APNS_TEAM_ID'),
        'bundle_id' => env('APNS_BUNDLE_ID', 'app.llibi.mobile'),
        'private_key' => env('APNS_PRIVATE_KEY'),
        'production' => env('APNS_PRODUCTION', false),
    ],

];
