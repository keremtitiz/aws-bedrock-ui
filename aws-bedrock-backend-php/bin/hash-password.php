<?php

declare(strict_types=1);

/**
 * .env için APP_PASSWORD_HASH üretir (Python sürümüyle aynı biçim).
 *   docker compose exec -it aws-bedrock-backend-php php bin/hash-password.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Auth;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function ask(string $prompt): string
{
    echo $prompt;
    $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : stream_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $value = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        echo PHP_EOL;
    }
    return rtrim((string) $value, "\r\n");
}

$pw = ask('Yeni şifre: ');
if (mb_strlen($pw) < 10) {
    fwrite(STDERR, "Şifre en az 10 karakter olmalı.\n");
    exit(1);
}
if ($pw !== ask('Tekrar: ')) {
    fwrite(STDERR, "Şifreler eşleşmiyor.\n");
    exit(1);
}
echo PHP_EOL . '.env dosyasına ekleyin:' . PHP_EOL . 'APP_PASSWORD_HASH=' . Auth::hashPassword($pw) . PHP_EOL;
