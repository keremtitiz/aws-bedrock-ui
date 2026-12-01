<?php

declare(strict_types=1);

namespace App;

/**
 * Kimlik doğrulama: kullanıcı adı/şifre ile oturum + programatik erişim için API anahtarı.
 * Hash biçimi Python sürümüyle aynıdır: pbkdf2_sha256:<tur>:<salt_hex>:<hash_hex>
 *
 * Şifre hash'i üretmek için:
 *   docker compose exec -it aws-bedrock-backend-php php bin/hash-password.php
 */
final class Auth
{
    public const COOKIE = 'bc_session';
    public const ITERATIONS = 600_000;

    // Kullanıcı adı yanlışken de aynı maliyette hesap yapılsın diye (zamanlama ile kullanıcı tespiti önlenir)
    private const DUMMY_HASH = 'pbkdf2_sha256:600000:00000000000000000000000000000000:'
        . '0000000000000000000000000000000000000000000000000000000000000000';

    private static function env(string $name, string $default = ''): string
    {
        $v = getenv($name);
        return $v === false ? $default : $v;
    }

    public static function username(): string
    {
        return trim(self::env('APP_USERNAME'));
    }

    private static function passwordHash(): string
    {
        return trim(self::env('APP_PASSWORD_HASH'));
    }

    private static function apiKey(): string
    {
        return trim(self::env('APP_API_KEY'));
    }

    public static function sessionSeconds(): int
    {
        return (int) ((float) self::env('SESSION_HOURS', '12') * 3600);
    }

    private static function cookieSecure(): bool
    {
        return in_array(strtolower(self::env('COOKIE_SECURE', 'false')), ['1', 'true', 'yes'], true);
    }

    private static function maxFailures(): int
    {
        return (int) self::env('LOGIN_MAX_FAILURES', '5');
    }

    private static function lockoutSeconds(): int
    {
        return (int) self::env('LOGIN_LOCKOUT_SECONDS', '900');
    }

    // ------------------------------------------------------------ şifre
    public static function hashPassword(string $password, int $iterations = self::ITERATIONS): string
    {
        $salt = random_bytes(16);
        $dk = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        return sprintf('pbkdf2_sha256:%d:%s:%s', $iterations, bin2hex($salt), bin2hex($dk));
    }

    public static function verifyHash(string $password, string $stored): bool
    {
        $parts = explode(':', $stored);
        if (count($parts) !== 4 || $parts[0] !== 'pbkdf2_sha256') {
            return false;
        }
        [, $iterations, $saltHex, $hashHex] = $parts;
        if (!ctype_digit($iterations) || !ctype_xdigit($saltHex) || !ctype_xdigit($hashHex) || strlen($saltHex) % 2) {
            return false;
        }
        $dk = hash_pbkdf2('sha256', $password, (string) hex2bin($saltHex), (int) $iterations, 32, true);
        return hash_equals(strtolower($hashHex), bin2hex($dk));
    }

    public static function loginConfigured(): bool
    {
        return self::username() !== '' && (self::passwordHash() !== '' || self::env('APP_PASSWORD') !== '');
    }

    public static function usesPlainPassword(): bool
    {
        return self::passwordHash() === '' && self::env('APP_PASSWORD') !== '';
    }

    public static function checkCredentials(string $username, string $password): bool
    {
        if (!self::loginConfigured()) {
            return false;
        }
        $userOk = hash_equals(self::username(), $username);
        if (self::passwordHash() !== '') {
            $pwOk = self::verifyHash($password, $userOk ? self::passwordHash() : self::DUMMY_HASH);
        } else {
            $pwOk = hash_equals(self::env('APP_PASSWORD'), $password);
        }
        return $userOk && $pwOk;
    }

    // ------------------------------------------------------------ deneme sınırı
    /** Kilitliyse kalan saniyeyi, değilse 0 döndürür. */
    public static function lockedFor(string $ip): int
    {
        $recent = Db::recentFailures($ip, self::lockoutSeconds());
        if (count($recent) >= self::maxFailures()) {
            return (int) ($recent[0] + self::lockoutSeconds() - microtime(true)) + 1;
        }
        return 0;
    }

    public static function recordFailure(string $ip): void
    {
        Db::recordFailure($ip);
    }

    public static function clearFailures(string $ip): void
    {
        Db::clearFailures($ip);
    }

    // ------------------------------------------------------------ oturum
    private static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Oturum açar ve çerezi ayarlar. */
    public static function startSession(string $ip, ?string $userAgent): void
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttl = self::sessionSeconds();
        Db::createSession(self::tokenHash($token), self::username(), microtime(true) + $ttl, $ip, $userAgent);
        setcookie(self::COOKIE, $token, [
            'expires' => time() + $ttl,
            'path' => '/',
            'secure' => self::cookieSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function endSession(): void
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (is_string($token) && $token !== '') {
            Db::deleteSession(self::tokenHash($token));
        }
        setcookie(self::COOKIE, '', [
            'expires' => 1,
            'path' => '/',
            'secure' => self::cookieSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function sessionUser(): ?string
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($token) || $token === '') {
            return null;
        }
        $sess = Db::getSession(self::tokenHash($token));
        // Kullanıcı adı değiştiyse eski oturumlar geçersiz
        if (!$sess || $sess['username'] !== self::username()) {
            return null;
        }
        return $sess['username'];
    }

    private static function apiKeyOk(): bool
    {
        $key = self::apiKey();
        if ($key === '') {
            return false;
        }
        $supplied = Http::header('X-API-Key') ?? '';
        $auth = Http::header('Authorization') ?? '';
        if ($supplied === '' && stripos($auth, 'bearer ') === 0) {
            $supplied = trim(substr($auth, 7));
        }
        return $supplied !== '' && hash_equals($key, $supplied);
    }

    /**
     * Maliyet kaydı için oturum kimliği: token hash'inin ilk 16 hanesi | 'api-key' | null.
     * Hash öneki çerezin kendisi değildir; kimlik doğrulamada kullanılamaz.
     */
    public static function sessionRef(): ?string
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (is_string($token) && $token !== '' && self::sessionUser()) {
            return substr(self::tokenHash($token), 0, 16);
        }
        return self::apiKeyOk() ? 'api-key' : null;
    }

    public static function currentIdentity(): ?string
    {
        return self::sessionUser() ?? (self::apiKeyOk() ? 'api-key' : null);
    }

    /** Oturum çerezi veya API anahtarı zorunlu; yoksa 401 ile çıkar. */
    public static function require(): string
    {
        return self::currentIdentity() ?? Http::error(401, 'Kimlik doğrulama gerekli.');
    }
}
