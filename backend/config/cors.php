<?php

return [
    'paths' => ['api/*', 'sanctum/*', 'login', 'logout', 'register', 'email/*', 'forgot-password', 'reset-password', 'mfa', 'mfa/*'],
    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => [rtrim((string) config('app.url'), '/')],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-XSRF-TOKEN'],
    'exposed_headers' => ['X-Request-ID'],
    'max_age' => 0,
    'supports_credentials' => true,
];
