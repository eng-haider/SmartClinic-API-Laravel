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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'chat_model' => env('OPENAI_CHAT_MODEL', 'gpt-4o-mini'),
        'analyzer_model' => env('OPENAI_ANALYZER_MODEL', 'gpt-4o-mini'),
        'embedding_model' => env('OPENAI_EMBEDDING_MODEL', 'text-embedding-3-small'),
    ],

    // Patient lookup for a clinic's own website (PublicPatientLookupController):
    // the clinics allowed to use it, comma separated, and an optional key the
    // site must send as X-Lookup-Key (set the same value on the site).
    'patient_lookup' => [
        'tenants' => array_values(array_filter(array_map('trim', explode(',', (string) env('PUBLIC_PATIENT_LOOKUP_TENANTS', '_internationalspecializedcenter'))))),
        'key' => env('PUBLIC_PATIENT_LOOKUP_KEY'),
    ],

    // The 3D planner web app that opens a patient's CBCT scan (ImagingStudyController)
    'planner' => [
        'url' => env('PLANNER_URL', 'https://planner.smartclinic.software'),
    ],

    // Free browser push notifications (see App\Services\WebPushService)
    'webpush' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@smartclinic.software'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

];
