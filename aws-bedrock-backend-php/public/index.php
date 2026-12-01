<?php

declare(strict_types=1);

/**
 * aws-bedrock v2 (PHP) - front controller.
 * Apache, var olan statik dosyaları (/static/*) doğrudan sunar; geri kalan her istek buraya gelir.
 */

use App\Api;
use App\Http;

require __DIR__ . '/../vendor/autoload.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

Http::securityHeaders($path);

/** [yöntem, desen, işleyici] */
$routes = [
    ['GET', '#^/$#', [Api::class, 'index']],
    ['GET', '#^/login$#', [Api::class, 'loginPage']],
    ['GET', '#^/costs$#', [Api::class, 'costsPage']],
    ['GET', '#^/docs$#', [Api::class, 'docs']],
    ['GET', '#^/openapi\.json$#', [Api::class, 'openapi']],
    ['GET', '#^/api/health$#', [Api::class, 'health']],
    ['POST', '#^/api/auth/login$#', [Api::class, 'login']],
    ['POST', '#^/api/auth/logout$#', [Api::class, 'logout']],
    ['GET', '#^/api/auth/me$#', [Api::class, 'me']],
    ['GET', '#^/api/models$#', [Api::class, 'models']],
    ['GET', '#^/api/conversations$#', [Api::class, 'conversations']],
    ['POST', '#^/api/conversations$#', [Api::class, 'createConversation']],
    ['GET', '#^/api/conversations/([A-Za-z0-9_-]+)$#', [Api::class, 'getConversation']],
    ['PATCH', '#^/api/conversations/([A-Za-z0-9_-]+)$#', [Api::class, 'patchConversation']],
    ['DELETE', '#^/api/conversations/([A-Za-z0-9_-]+)$#', [Api::class, 'deleteConversation']],
    ['GET', '#^/api/history$#', [Api::class, 'history']],
    ['POST', '#^/api/chat$#', [Api::class, 'chat']],
    ['GET', '#^/api/costs$#', [Api::class, 'costs']],
    ['GET', '#^/api/prices$#', [Api::class, 'prices']],
    ['POST', '#^/api/prices$#', [Api::class, 'updatePrice']],
];

try {
    $pathMatched = false;
    foreach ($routes as [$m, $pattern, $handler]) {
        if (!preg_match($pattern, $path, $params)) {
            continue;
        }
        $pathMatched = true;
        if ($m === $method || ($m === 'GET' && $method === 'HEAD')) {
            $handler(...array_slice($params, 1));
        }
    }
    $pathMatched ? Http::error(405, 'Method Not Allowed') : Http::error(404, 'Not Found');
} catch (\Throwable $e) {
    App\Log::error('İşlenmeyen hata: ' . $e);
    if (!headers_sent()) {
        Http::error(500, 'Internal Server Error');
    }
}
