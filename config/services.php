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

    'trello' => [
        'app_url' => env('TRELLO_APP_URL'),
        'sale_webhook_url' => env('TRELLO_SALE_WEBHOOK_URL'),
        'sale_webhook_token' => env('TRELLO_SALE_WEBHOOK_TOKEN'),
    ],

    'hrm' => [
        'url' => env('HRM_APP_URL'),
        // Shared with HRM: SSO token verification and trusted user provisioning (X-SSO-Secret).
        'sso_secret' => env('SSO_SHARED_SECRET'),
    ],

    'orbit_brief' => [
        'api_key' => env('ORBIT_BRIEF_API_KEY'),
    ],

    // Messenger / Instagram webhook (App Dashboard values).
    'meta' => [
        'app_secret' => env('META_APP_SECRET'),
        'verify_token' => env('META_VERIFY_TOKEN'),
    ],

    // CompanyOS hub (header X-Service-Key): read-only /api/v1/service/* and,
    // with a separate key, /api/v1/service/actions/* for approved agent actions.
    'companyos' => [
        'service_key' => env('COMPANYOS_SERVICE_KEY'),
        'action_key' => env('COMPANYOS_ACTION_KEY'),
    ],

];
