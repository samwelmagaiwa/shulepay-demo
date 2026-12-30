<?php

$allowed = array_filter([
    'http://localhost:5173',
    'http://localhost:3000',
    'http://127.0.0.1:5173',
    env('FRONTEND_URL'),
    env('APP_URL'),
]);

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_unique($allowed)),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'X-Locale'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => true,
];
