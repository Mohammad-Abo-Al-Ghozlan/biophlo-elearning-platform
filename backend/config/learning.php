<?php

return [
    'provider_sandbox' => (bool) env('BIOPHLO_PROVIDER_SANDBOX', false),
    'runtime' => [
        'enabled' => (bool) env('BIOPHLO_RUNTIME_ENABLED', false),
        'app_id' => env('SCORM_CLOUD_APP_ID', ''),
        'app_secret' => env('SCORM_CLOUD_APP_SECRET', ''),
        'postback_user' => env('SCORM_CLOUD_POSTBACK_USER', ''),
        'postback_secret' => env('SCORM_CLOUD_POSTBACK_SECRET', ''),
    ],
];
