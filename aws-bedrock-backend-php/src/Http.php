<?php

declare(strict_types=1);

namespace App;

/** HTTP yardımcıları: JSON yanıt, hata, gövde okuma, başlıklar. */
final class Http
{
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public const CSP = "default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self'; "
        . "img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; "
        . "form-action 'self'; object-src 'none'";

    // Swagger UI kendi CSS'inde satır içi stil kullanıyor
    public const DOCS_CSP = "default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data:; connect-src 'self'; "
        . "frame-ancestors 'none'; base-uri 'none'; object-src 'none'";

    public static function securityHeaders(string $path): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('Content-Security-Policy: ' . self::CSP);
        if (str_starts_with($path, '/api/')) {
            header('Cache-Control: no-store');
        }
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $k => $v) {
            header("$k: $v");
        }
        echo json_encode($data, self::JSON_FLAGS);
        exit;
    }

    public static function error(int $status, string $detail, array $headers = []): never
    {
        self::json(['detail' => $detail], $status, $headers);
    }

    public static function redirect(string $location, int $status = 303): never
    {
        http_response_code($status);
        header('Location: ' . $location);
        exit;
    }

    public static function html(string $file): never
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        readfile($file);
        exit;
    }

    /** JSON gövdeyi dizi olarak döndürür; geçersizse 422. */
    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            self::error(422, 'Gövde geçerli bir JSON nesnesi olmalı.');
        }
        return $data;
    }

    /** Büyük/küçük harf duyarsız istek başlığı. */
    public static function header(string $name): ?string
    {
        static $headers = null;
        if ($headers === null) {
            $headers = array_change_key_case(function_exists('getallheaders') ? (getallheaders() ?: []) : [], CASE_LOWER);
        }
        $v = $headers[strtolower($name)] ?? null;
        return is_string($v) ? $v : null;
    }

    public static function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function queryBool(string $name, bool $default = false): bool
    {
        if (!isset($_GET[$name])) {
            return $default;
        }
        return filter_var($_GET[$name], FILTER_VALIDATE_BOOLEAN);
    }

    public static function queryInt(string $name, int $default, int $max): int
    {
        if (!isset($_GET[$name]) || $_GET[$name] === '') {
            return $default;
        }
        $v = filter_var($_GET[$name], FILTER_VALIDATE_INT);
        if ($v === false || $v < 0 || $v > $max) {
            self::error(422, "'$name' 0 ile $max arasında bir tam sayı olmalı.");
        }
        return $v;
    }

    public static function queryString(string $name): ?string
    {
        $v = $_GET[$name] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }
}
