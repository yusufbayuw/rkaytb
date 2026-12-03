<?php

declare(strict_types=1);

// This router is used exclusively by the Playwright PHP server, bound to loopback.
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'browser-testing' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);

    return true;
}

$client = $_SERVER['HTTP_X_RKA_BROWSER_CLIENT'] ?? null;
if ($client !== null) {
    unset($_SERVER['HTTP_X_RKA_BROWSER_CLIENT']);
    if (!str_starts_with($client, '127.42.') || !filter_var($client, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        http_response_code(400);

        return true;
    }
    $_SERVER['REMOTE_ADDR'] = $client;
}

return require dirname(__DIR__).'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
