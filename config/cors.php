<?php

$rawOrigins = trim((string) env('CORS_ALLOWED_ORIGINS', ''));
$parsedOrigins = $rawOrigins !== ''
    ? (preg_split('/[\s,]+/', $rawOrigins, -1, PREG_SPLIT_NO_EMPTY) ?: [])
    : [];

if ($parsedOrigins === []) {
    $parsedOrigins = array_values(array_unique(array_filter([
        rtrim((string) env('FRONTEND_URL', ''), '/'),
        rtrim((string) env('APP_URL', ''), '/'),
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ])));
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $parsedOrigins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['*'],
    'max_age' => 86400,
    'supports_credentials' => false,
];
