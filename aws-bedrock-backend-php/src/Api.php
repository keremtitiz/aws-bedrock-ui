<?php

declare(strict_types=1);

namespace App;

/** Uç nokta işleyicileri. Davranış ve yanıt biçimleri Python sürümüyle (v1) aynıdır. */
final class Api
{
    private const STATIC_DIR = __DIR__ . '/../public/static';

    private static function defaultMaxTokens(): int
    {
        return (int) (getenv('DEFAULT_MAX_TOKENS') ?: 4096);
    }

    // ------------------------------------------------------------ doğrulama yardımcıları
    private static function str(array $b, string $key, bool $required = false, ?int $max = null, int $min = 0): ?string
    {
        if (!array_key_exists($key, $b) || $b[$key] === null) {
            return $required ? Http::error(422, "'$key' alanı zorunlu.") : null;
        }
        if (!is_string($b[$key])) {
            Http::error(422, "'$key' metin olmalı.");
        }
        $len = mb_strlen($b[$key]);
        if ($len < $min || ($max !== null && $len > $max)) {
            Http::error(422, "'$key' uzunluğu geçersiz.");
        }
        return $b[$key];
    }

    private static function num(array $b, string $key, float $min, float $max, bool $int = false): int|float|null
    {
        if (!array_key_exists($key, $b) || $b[$key] === null) {
            return null;
        }
        $v = $b[$key];
        if ($int ? !is_int($v) : !(is_int($v) || is_float($v))) {
            Http::error(422, "'$key' " . ($int ? 'tam sayı' : 'sayı') . ' olmalı.');
        }
        if ($v < $min || $v > $max) {
            Http::error(422, "'$key' $min ile $max arasında olmalı.");
        }
        return $int ? $v : (float) $v;
    }

    private static function bool(array $b, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $b) || $b[$key] === null) {
            return $default;
        }
        if (!is_bool($b[$key])) {
            Http::error(422, "'$key' true/false olmalı.");
        }
        return $b[$key];
    }

    private static function loginRedirect(string $next): never
    {
        Http::redirect('/login?next=' . str_replace('%2F', '/', rawurlencode($next)));
    }

    // ------------------------------------------------------------ genel
    public static function health(): never
    {
        Http::json(['status' => 'ok']);
    }

    public static function index(): never
    {
        if (!Auth::sessionUser()) {
            self::loginRedirect('/');
        }
        Http::html(self::STATIC_DIR . '/index.html');
    }

    public static function costsPage(): never
    {
        if (!Auth::sessionUser()) {
            self::loginRedirect('/costs');
        }
        Http::html(self::STATIC_DIR . '/costs.html');
    }

    public static function loginPage(): never
    {
        if (Auth::sessionUser()) {
            Http::redirect('/');
        }
        Http::html(self::STATIC_DIR . '/login.html');
    }

    public static function docs(): never
    {
        if (!Auth::currentIdentity()) {
            self::loginRedirect('/docs');
        }
        header('Content-Security-Policy: ' . Http::DOCS_CSP);
        Http::html(__DIR__ . '/../resources/docs.html');
    }

    public static function openapi(): never
    {
        Auth::require();
        header('Content-Type: application/json; charset=utf-8');
        readfile(__DIR__ . '/../resources/openapi.json');
        exit;
    }

    // ------------------------------------------------------------ giriş / çıkış
    public static function login(): never
    {
        $b = Http::body();
        $username = self::str($b, 'username', true, 200);
        $password = self::str($b, 'password', true, 1000);

        if (!Auth::loginConfigured()) {
            Http::error(503, 'Giriş yapılandırılmamış (APP_USERNAME / APP_PASSWORD_HASH).');
        }
        $ip = Http::clientIp();
        $wait = Auth::lockedFor($ip);
        if ($wait > 0) {
            Http::error(429, "Çok fazla hatalı deneme. $wait saniye sonra tekrar deneyin.", ['Retry-After' => (string) $wait]);
        }
        if (!Auth::checkCredentials($username, $password)) {
            Auth::recordFailure($ip);
            Log::warning(sprintf('Hatalı giriş denemesi: ip=%s kullanıcı=%s', $ip, json_encode(mb_substr($username, 0, 50), Http::JSON_FLAGS)));
            usleep(500_000);
            Http::error(401, 'Kullanıcı adı veya şifre hatalı.');
        }
        Auth::clearFailures($ip);
        Auth::startSession($ip, Http::header('User-Agent'));
        Log::info(sprintf('Giriş başarılı: ip=%s kullanıcı=%s', $ip, Auth::username()));
        Http::json(['username' => Auth::username(), 'expires_in' => Auth::sessionSeconds()]);
    }

    public static function logout(): never
    {
        Auth::endSession();
        Http::json(['ok' => true]);
    }

    public static function me(): never
    {
        // session_id: maliyet sayfasında "bu oturum"u işaretlemek için (çerez değil, hash öneki)
        Http::json(['username' => Auth::require(), 'session_id' => Auth::sessionRef()]);
    }

    // ------------------------------------------------------------ modeller / geçmiş
    public static function models(): never
    {
        Auth::require();
        Http::json(Bedrock::listModels(Http::queryBool('refresh')));
    }

    public static function conversations(): never
    {
        Auth::require();
        Http::json(Db::listConversations(Http::queryString('q'), Http::queryInt('limit', 200, 1000)));
    }

    public static function createConversation(): never
    {
        Auth::require();
        $b = Http::body();
        $conv = Db::createConversation(
            self::str($b, 'title') ?? 'Yeni konuşma',
            self::str($b, 'model_id'),
            self::str($b, 'system_prompt'),
        );
        Http::json($conv, 201);
    }

    public static function getConversation(string $id): never
    {
        Auth::require();
        Http::json(Db::getConversation($id) ?? Http::error(404, 'Konuşma bulunamadı'));
    }

    public static function patchConversation(string $id): never
    {
        Auth::require();
        $b = Http::body();
        $fields = array_filter([
            'title' => self::str($b, 'title'),
            'model_id' => self::str($b, 'model_id'),
            'system_prompt' => self::str($b, 'system_prompt'),
        ], fn ($v) => $v !== null);
        if (!Db::getConversation($id, false)) {
            Http::error(404, 'Konuşma bulunamadı');
        }
        Http::json(Db::updateConversation($id, $fields));
    }

    public static function deleteConversation(string $id): never
    {
        Auth::require();
        if (!Db::deleteConversation($id)) {
            Http::error(404, 'Konuşma bulunamadı');
        }
        Http::json(['deleted' => $id]);
    }

    public static function history(): never
    {
        Auth::require();
        Http::json(Db::listQueries(Http::queryString('q'), Http::queryInt('limit', 500, 5000)));
    }

    // ------------------------------------------------------------ maliyet
    private static function queryFloat(string $name): ?float
    {
        if (!isset($_GET[$name]) || $_GET[$name] === '') {
            return null;
        }
        $v = filter_var($_GET[$name], FILTER_VALIDATE_FLOAT);
        if ($v === false) {
            Http::error(422, "'$name' sayı olmalı (Unix zaman damgası).");
        }
        return (float) $v;
    }

    public static function costs(): never
    {
        Auth::require();
        Http::json(Costs::report(self::queryFloat('from'), self::queryFloat('to')));
    }

    public static function prices(): never
    {
        Auth::require();
        Http::json(Costs::priceTable());
    }

    public static function updatePrice(): never
    {
        Auth::require();
        $b = Http::body();
        $modelId = self::str($b, 'model_id', true, 300, 1);
        $in = self::num($b, 'input_per_mtok', 0, 100_000);
        $out = self::num($b, 'output_per_mtok', 0, 100_000);
        if ($in === null && $out === null) {
            Db::deletePriceOverride($modelId);
            Http::json(['model_id' => $modelId, 'override' => null]);
        }
        if ($in === null || $out === null) {
            Http::error(422, 'Giriş ve çıkış fiyatı birlikte verilmeli.');
        }
        Db::setPriceOverride($modelId, (float) $in, (float) $out);
        $table = Costs::priceTable();
        Http::json(['model_id' => $modelId, 'override' => $table['overrides']->$modelId]);
    }

    // ------------------------------------------------------------ sohbet
    public static function chat(): never
    {
        Auth::require();
        $b = Http::body();
        $message = self::str($b, 'message', true, null, 1);
        $modelId = self::str($b, 'model_id', true);
        $conversationId = self::str($b, 'conversation_id');
        $bodySystem = self::str($b, 'system');
        $maxTokens = self::num($b, 'max_tokens', 1, 200_000, true);
        $temperature = self::num($b, 'temperature', 0, 2);
        $topP = self::num($b, 'top_p', 0, 1);
        $useHistory = self::bool($b, 'use_history', true);
        $stream = self::bool($b, 'stream', false);

        // Konuşmayı bul veya oluştur
        if ($conversationId !== null) {
            $conv = Db::getConversation($conversationId) ?? Http::error(404, 'Konuşma bulunamadı');
            $system = $bodySystem ?? $conv['system_prompt'];
            if ($bodySystem !== null && $bodySystem !== $conv['system_prompt']) {
                Db::updateConversation($conv['id'], ['system_prompt' => $bodySystem]);
            }
            $prior = $useHistory ? $conv['messages'] : [];
        } else {
            $firstLine = preg_split('/\R/u', trim($message))[0] ?? '';
            $title = mb_substr($firstLine, 0, 80) ?: 'Yeni konuşma';
            $conv = Db::createConversation($title, $modelId, $bodySystem);
            $system = $bodySystem;
            $prior = [];
        }

        $cid = $conv['id'];
        Db::updateConversation($cid, ['model_id' => $modelId]);
        Db::addMessage($cid, 'user', $message, ['model_id' => $modelId]);

        $messages = Bedrock::buildMessages([...$prior, ['role' => 'user', 'content' => $message]]);
        $req = Bedrock::buildRequest($modelId, $messages, $system, $maxTokens ?? self::defaultMaxTokens(), $temperature, $topP);

        set_time_limit(0);
        $sessionRef = Auth::sessionRef();
        if (!$stream) {
            self::chatJson($cid, $modelId, $req, $sessionRef);
        }
        self::chatStream($cid, $conv['title'], $modelId, $req, $sessionRef);
    }

    private static function chatJson(string $cid, string $modelId, array $req, ?string $sessionRef): never
    {
        $started = microtime(true);
        try {
            $r = Bedrock::converse($req);
        } catch (\Throwable $e) {
            $msg = Bedrock::errorMessage($e);
            Db::addMessage($cid, 'error', $msg, ['model_id' => $modelId]);
            Http::json(['conversation_id' => $cid, 'error' => $msg], 502);
        }
        $latency = $r['latency_ms'] ?: (int) ((microtime(true) - $started) * 1000);
        $mid = Db::addMessage($cid, 'assistant', $r['text'], [
            'model_id' => $modelId,
            'auth_session' => $sessionRef,
            'input_tokens' => $r['input_tokens'],
            'output_tokens' => $r['output_tokens'],
            'latency_ms' => $latency,
            'stop_reason' => $r['stop_reason'],
        ]);
        Http::json([
            'conversation_id' => $cid,
            'message_id' => $mid,
            'model_id' => $modelId,
            'answer' => $r['text'],
            'reasoning' => $r['reasoning'],
            'stop_reason' => $r['stop_reason'],
            'usage' => ['input_tokens' => $r['input_tokens'], 'output_tokens' => $r['output_tokens']],
            'latency_ms' => $latency,
        ]);
    }

    private static function chatStream(string $cid, string $title, string $modelId, array $req, ?string $sessionRef): never
    {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1');
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (array $payload): void {
            echo 'data: ' . json_encode($payload, Http::JSON_FLAGS) . "\n\n";
            flush();
        };

        $send(['type' => 'meta', 'conversation_id' => $cid, 'title' => $title]);
        $text = '';
        $usage = [];
        $stopReason = null;
        $started = microtime(true);
        try {
            foreach (Bedrock::converseStream($req) as [$kind, $data]) {
                switch ($kind) {
                    case 'text':
                        $text .= $data;
                        $send(['type' => 'delta', 'text' => $data]);
                        break;
                    case 'reasoning':
                        $send(['type' => 'reasoning', 'text' => $data]);
                        break;
                    case 'stop':
                        $stopReason = $data;
                        break;
                    case 'usage':
                        $usage = $data;
                        break;
                }
            }
        } catch (\Throwable $e) {
            $msg = Bedrock::errorMessage($e);
            if ($text !== '') {
                Db::addMessage($cid, 'assistant', $text, ['model_id' => $modelId, 'stop_reason' => 'error']);
            }
            Db::addMessage($cid, 'error', $msg, ['model_id' => $modelId]);
            $send(['type' => 'error', 'error' => $msg]);
            exit;
        }
        $latency = ($usage['latency_ms'] ?? null) ?: (int) ((microtime(true) - $started) * 1000);
        $mid = Db::addMessage($cid, 'assistant', $text, [
            'model_id' => $modelId,
            'auth_session' => $sessionRef,
            'input_tokens' => $usage['input_tokens'] ?? null,
            'output_tokens' => $usage['output_tokens'] ?? null,
            'latency_ms' => $latency,
            'stop_reason' => $stopReason,
        ]);
        $send([
            'type' => 'done',
            'message_id' => $mid,
            'stop_reason' => $stopReason,
            'usage' => [
                'input_tokens' => $usage['input_tokens'] ?? null,
                'output_tokens' => $usage['output_tokens'] ?? null,
            ],
            'latency_ms' => $latency,
        ]);
        exit;
    }
}
