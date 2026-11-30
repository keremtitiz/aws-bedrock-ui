<?php

declare(strict_types=1);

namespace App;

/**
 * Container çıktısına (docker logs) doğrudan yazar.
 * error_log() Apache üzerinden geçtiği için UTF-8 karakterleri \xNN biçiminde kaçışlıyor.
 */
final class Log
{
    public static function write(string $level, string $message): void
    {
        $line = sprintf("%s %-7s %s\n", date('Y-m-d H:i:s'), strtoupper($level) . ':', $message);
        @file_put_contents('php://stderr', $line);
    }

    public static function info(string $message): void
    {
        self::write('info', $message);
    }

    public static function warning(string $message): void
    {
        self::write('warning', $message);
    }

    public static function error(string $message): void
    {
        self::write('error', $message);
    }
}
