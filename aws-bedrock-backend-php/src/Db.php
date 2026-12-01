<?php

declare(strict_types=1);

namespace App;

use PDO;

/**
 * SQLite tabanlı sorgu/konuşma geçmişi ve oturumlar.
 * Şema Python sürümüyle (v1) birebir aynıdır; iki sürüm aynı veritabanını kullanabilir.
 */
final class Db
{
    private static ?PDO $pdo = null;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS conversations (
            id            TEXT PRIMARY KEY,
            title         TEXT NOT NULL,
            model_id      TEXT,
            system_prompt TEXT,
            created_at    REAL NOT NULL,
            updated_at    REAL NOT NULL
        );
        CREATE TABLE IF NOT EXISTS messages (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id TEXT NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
            role            TEXT NOT NULL,
            content         TEXT NOT NULL,
            model_id        TEXT,
            input_tokens    INTEGER,
            output_tokens   INTEGER,
            latency_ms      INTEGER,
            stop_reason     TEXT,
            created_at      REAL NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_messages_conv ON messages(conversation_id, id);
        CREATE INDEX IF NOT EXISTS idx_conv_updated ON conversations(updated_at DESC);
        CREATE TABLE IF NOT EXISTS sessions (
            token_hash  TEXT PRIMARY KEY,
            username    TEXT NOT NULL,
            created_at  REAL NOT NULL,
            expires_at  REAL NOT NULL,
            ip          TEXT,
            user_agent  TEXT
        );
        -- PHP'de istekler arasında bellek paylaşılmadığı için hatalı giriş sayacı burada tutulur
        CREATE TABLE IF NOT EXISTS login_failures (
            ip  TEXT NOT NULL,
            ts  REAL NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_login_failures ON login_failures(ip, ts);
        -- Her Bedrock çağrısının token kaydı. Konuşma silinse de kalır (maliyet geçmişi kaybolmasın).
        CREATE TABLE IF NOT EXISTS usage_log (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            message_id      INTEGER UNIQUE,
            conversation_id TEXT,
            model_id        TEXT NOT NULL,
            input_tokens    INTEGER NOT NULL DEFAULT 0,
            output_tokens   INTEGER NOT NULL DEFAULT 0,
            auth_session    TEXT,
            created_at      REAL NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_usage_time ON usage_log(created_at);
        CREATE TABLE IF NOT EXISTS auth_session_log (
            id          TEXT PRIMARY KEY,
            username    TEXT,
            ip          TEXT,
            user_agent  TEXT,
            started_at  REAL NOT NULL
        );
        CREATE TABLE IF NOT EXISTS model_prices (
            model_id        TEXT PRIMARY KEY,
            input_per_mtok  REAL NOT NULL,
            output_per_mtok REAL NOT NULL,
            updated_at      REAL NOT NULL
        );
        SQL;

    // Eski kayıtları yeni tablolara aktarır (Python sürümüyle aynı); tekrar çalışması güvenlidir.
    private const BACKFILL = <<<'SQL'
        INSERT OR IGNORE INTO usage_log (message_id, conversation_id, model_id, input_tokens, output_tokens, auth_session, created_at)
            SELECT id, conversation_id, model_id, COALESCE(input_tokens, 0), COALESCE(output_tokens, 0), NULL, created_at
            FROM messages
            WHERE role = 'assistant' AND model_id IS NOT NULL AND (input_tokens IS NOT NULL OR output_tokens IS NOT NULL);
        INSERT OR IGNORE INTO auth_session_log (id, username, ip, user_agent, started_at)
            SELECT substr(token_hash, 1, 16), username, ip, user_agent, created_at FROM sessions;
        SQL;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $path = getenv('DB_PATH') ?: '/data/bedrock.db';
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 30,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec(self::SCHEMA);
            // PHP'de kalıcı süreç yok: aktarımı her istekte değil, container başına bir kez çalıştır
            $marker = sys_get_temp_dir() . '/bc_backfill_' . md5($path . filemtime(__FILE__));
            if (!is_file($marker)) {
                $pdo->exec(self::BACKFILL);
                @touch($marker);
            }
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    private static function now(): float
    {
        return microtime(true);
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    // ------------------------------------------------------------ konuşmalar
    public static function createConversation(string $title, ?string $modelId, ?string $systemPrompt): array
    {
        $now = self::now();
        $id = self::newId();
        self::pdo()->prepare(
            'INSERT INTO conversations (id, title, model_id, system_prompt, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$id, $title, $modelId, $systemPrompt, $now, $now]);
        return self::getConversation($id, false);
    }

    public static function getConversation(string $id, bool $withMessages = true): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM conversations WHERE id = ?');
        $st->execute([$id]);
        $conv = $st->fetch();
        if (!$conv) {
            return null;
        }
        if ($withMessages) {
            $st = self::pdo()->prepare('SELECT * FROM messages WHERE conversation_id = ? ORDER BY id');
            $st->execute([$id]);
            $conv['messages'] = $st->fetchAll();
        }
        return $conv;
    }

    public static function listConversations(?string $q = null, int $limit = 200): array
    {
        $sql = 'SELECT c.*, (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS message_count
                FROM conversations c';
        $params = [];
        if ($q !== null) {
            $sql .= ' WHERE c.title LIKE ? OR EXISTS (
                        SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND m.content LIKE ?)';
            $like = "%$q%";
            $params = [$like, $like];
        }
        $sql .= ' ORDER BY c.updated_at DESC LIMIT ' . (int) $limit;
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function updateConversation(string $id, array $fields): ?array
    {
        $allowed = array_intersect_key($fields, array_flip(['title', 'model_id', 'system_prompt']));
        $allowed['updated_at'] = self::now();
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($allowed)));
        self::pdo()->prepare("UPDATE conversations SET $sets WHERE id = ?")
            ->execute([...array_values($allowed), $id]);
        return self::getConversation($id, false);
    }

    public static function deleteConversation(string $id): bool
    {
        $st = self::pdo()->prepare('DELETE FROM conversations WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    public static function addMessage(string $cid, string $role, string $content, array $meta = []): int
    {
        $now = self::now();
        $pdo = self::pdo();
        $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, model_id, input_tokens, output_tokens,
             latency_ms, stop_reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $cid, $role, $content,
            $meta['model_id'] ?? null,
            $meta['input_tokens'] ?? null,
            $meta['output_tokens'] ?? null,
            $meta['latency_ms'] ?? null,
            $meta['stop_reason'] ?? null,
            $now,
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE conversations SET updated_at = ? WHERE id = ?')->execute([$now, $cid]);
        if ($role === 'assistant' && !empty($meta['model_id'])
            && (($meta['input_tokens'] ?? null) !== null || ($meta['output_tokens'] ?? null) !== null)) {
            $pdo->prepare(
                'INSERT INTO usage_log (message_id, conversation_id, model_id, input_tokens, output_tokens, auth_session, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $id, $cid, $meta['model_id'], (int) ($meta['input_tokens'] ?? 0), (int) ($meta['output_tokens'] ?? 0),
                $meta['auth_session'] ?? null, $now,
            ]);
        }
        return $id;
    }

    /** Kullanıcının attığı tüm sorgular (düz liste, en yeni önce). */
    public static function listQueries(?string $q = null, int $limit = 500): array
    {
        $sql = "SELECT m.id, m.conversation_id, c.title, m.content, m.model_id, m.created_at
                FROM messages m JOIN conversations c ON c.id = m.conversation_id
                WHERE m.role = 'user'";
        $params = [];
        if ($q !== null) {
            $sql .= ' AND m.content LIKE ?';
            $params[] = "%$q%";
        }
        $sql .= ' ORDER BY m.id DESC LIMIT ' . (int) $limit;
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    // ------------------------------------------------------------ oturumlar
    public static function createSession(string $tokenHash, string $username, float $expiresAt, ?string $ip, ?string $ua): void
    {
        $now = self::now();
        $pdo = self::pdo();
        $pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([$now]);
        $pdo->prepare(
            'INSERT INTO sessions (token_hash, username, created_at, expires_at, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$tokenHash, $username, $now, $expiresAt, $ip, mb_substr($ua ?? '', 0, 300)]);
        $pdo->prepare(
            'INSERT OR IGNORE INTO auth_session_log (id, username, ip, user_agent, started_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([substr($tokenHash, 0, 16), $username, $ip, mb_substr($ua ?? '', 0, 300), $now]);
    }

    public static function getSession(string $tokenHash): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM sessions WHERE token_hash = ? AND expires_at > ?');
        $st->execute([$tokenHash, self::now()]);
        return $st->fetch() ?: null;
    }

    public static function deleteSession(string $tokenHash): void
    {
        self::pdo()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([$tokenHash]);
    }

    // ------------------------------------------------------------ hatalı giriş sayacı
    /** @return float[] pencere içindeki hatalı deneme zamanları (eskiden yeniye) */
    public static function recentFailures(string $ip, int $windowSeconds): array
    {
        $cutoff = self::now() - $windowSeconds;
        $pdo = self::pdo();
        $pdo->prepare('DELETE FROM login_failures WHERE ts < ?')->execute([$cutoff]);
        $st = $pdo->prepare('SELECT ts FROM login_failures WHERE ip = ? ORDER BY ts');
        $st->execute([$ip]);
        return array_map('floatval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function recordFailure(string $ip): void
    {
        self::pdo()->prepare('INSERT INTO login_failures (ip, ts) VALUES (?, ?)')->execute([$ip, self::now()]);
    }

    public static function clearFailures(string $ip): void
    {
        self::pdo()->prepare('DELETE FROM login_failures WHERE ip = ?')->execute([$ip]);
    }

    // ------------------------------------------------------------ maliyet
    public static function usageRows(?float $start, ?float $end): array
    {
        $st = self::pdo()->prepare(
            'SELECT u.id, u.conversation_id, u.model_id, u.input_tokens, u.output_tokens, u.auth_session, u.created_at,
                    c.title AS conversation_title,
                    s.username AS session_username, s.ip AS session_ip, s.user_agent AS session_user_agent,
                    s.started_at AS session_started_at
             FROM usage_log u
             LEFT JOIN conversations c ON c.id = u.conversation_id
             LEFT JOIN auth_session_log s ON s.id = u.auth_session
             WHERE (? IS NULL OR u.created_at >= ?) AND (? IS NULL OR u.created_at < ?)
             ORDER BY u.created_at, u.id'
        );
        $st->execute([$start, $start, $end, $end]);
        return $st->fetchAll();
    }

    public static function priceOverrides(): array
    {
        $out = [];
        foreach (self::pdo()->query('SELECT * FROM model_prices ORDER BY model_id')->fetchAll() as $r) {
            $out[$r['model_id']] = $r;
        }
        return $out;
    }

    public static function setPriceOverride(string $modelId, float $input, float $output): void
    {
        self::pdo()->prepare(
            'INSERT INTO model_prices (model_id, input_per_mtok, output_per_mtok, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(model_id) DO UPDATE SET input_per_mtok = excluded.input_per_mtok,
             output_per_mtok = excluded.output_per_mtok, updated_at = excluded.updated_at'
        )->execute([$modelId, $input, $output, self::now()]);
    }

    public static function deletePriceOverride(string $modelId): void
    {
        self::pdo()->prepare('DELETE FROM model_prices WHERE model_id = ?')->execute([$modelId]);
    }
}
