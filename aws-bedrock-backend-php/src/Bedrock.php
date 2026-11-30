<?php

declare(strict_types=1);

namespace App;

use Aws\Bedrock\BedrockClient;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Exception\AwsException;

/** Amazon Bedrock erişimi (Converse API - tüm sağlayıcılar için ortak arayüz). */
final class Bedrock
{
    private const MODELS_TTL = 600;
    private static ?BedrockClient $control = null;
    private static ?BedrockRuntimeClient $runtime = null;

    public static function region(): string
    {
        return getenv('AWS_REGION') ?: (getenv('AWS_DEFAULT_REGION') ?: 'us-east-1');
    }

    private static function config(): array
    {
        return [
            'region' => self::region(),
            'version' => 'latest',
            'http' => [
                'timeout' => (int) (getenv('BEDROCK_READ_TIMEOUT') ?: 600),
                'connect_timeout' => 10,
            ],
            'retries' => ['mode' => 'adaptive', 'max_attempts' => 3],
        ];
    }

    public static function control(): BedrockClient
    {
        return self::$control ??= new BedrockClient(self::config());
    }

    public static function runtime(): BedrockRuntimeClient
    {
        return self::$runtime ??= new BedrockRuntimeClient(self::config());
    }

    public static function errorMessage(\Throwable $e): string
    {
        if ($e instanceof AwsException) {
            $code = $e->getAwsErrorCode() ?: 'AwsException';
            $msg = $e->getAwsErrorMessage() ?: $e->getMessage();
            return "$code: $msg";
        }
        return (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage();
    }

    /** On-demand metin modelleri + sistem tanımlı inference profilleri. */
    public static function listModels(bool $refresh = false): array
    {
        $cacheFile = sys_get_temp_dir() . '/bc_models_' . md5(self::region()) . '.json';
        if (!$refresh && is_file($cacheFile) && time() - filemtime($cacheFile) < self::MODELS_TTL) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $models = [];
        $errors = [];

        try {
            $resp = self::control()->listFoundationModels(['byOutputModality' => 'TEXT']);
            foreach ($resp['modelSummaries'] ?? [] as $m) {
                if (($m['modelLifecycle']['status'] ?? null) !== 'ACTIVE') {
                    continue;
                }
                if (!in_array('ON_DEMAND', $m['inferenceTypesSupported'] ?? [], true)) {
                    continue;
                }
                $models[] = [
                    'id' => $m['modelId'],
                    'name' => $m['modelName'] ?? $m['modelId'],
                    'provider' => $m['providerName'] ?? '',
                    'type' => 'foundation-model',
                    'streaming' => $m['responseStreamingSupported'] ?? true,
                ];
            }
        } catch (\Throwable $e) {
            $errors[] = 'list_foundation_models: ' . self::errorMessage($e);
        }

        try {
            $token = null;
            do {
                $args = ['typeEquals' => 'SYSTEM_DEFINED', 'maxResults' => 100];
                if ($token) {
                    $args['nextToken'] = $token;
                }
                $resp = self::control()->listInferenceProfiles($args);
                foreach ($resp['inferenceProfileSummaries'] ?? [] as $p) {
                    if (($p['status'] ?? null) !== 'ACTIVE') {
                        continue;
                    }
                    $pid = $p['inferenceProfileId'];
                    // "us.anthropic.claude-..." -> "Anthropic"
                    $parts = explode('.', $pid);
                    $models[] = [
                        'id' => $pid,
                        'name' => $p['inferenceProfileName'] ?? $pid,
                        'provider' => count($parts) > 2 ? ucfirst(strtolower($parts[1])) : '',
                        'type' => 'inference-profile',
                        'streaming' => true,
                    ];
                }
                $token = $resp['nextToken'] ?? null;
            } while ($token);
        } catch (\Throwable $e) {
            $errors[] = 'list_inference_profiles: ' . self::errorMessage($e);
        }

        $known = array_column($models, 'id');
        $extra = array_filter(array_map('trim', explode(',', (string) getenv('EXTRA_MODEL_IDS'))));
        foreach ($extra as $mid) {
            if (!in_array($mid, $known, true)) {
                $models[] = ['id' => $mid, 'name' => $mid, 'provider' => 'custom', 'type' => 'custom', 'streaming' => true];
            }
        }

        usort($models, fn ($a, $b) => [mb_strtolower($a['provider']), mb_strtolower($a['name'])]
            <=> [mb_strtolower($b['provider']), mb_strtolower($b['name'])]);

        $data = ['region' => self::region(), 'models' => $models, 'errors' => $errors];
        if ($models) {
            @file_put_contents($cacheFile, json_encode($data, Http::JSON_FLAGS), LOCK_EX);
        }
        return $data;
    }

    /**
     * DB mesajlarını Converse formatına çevirir.
     * Converse; user ile başlayan ve user/assistant sırayla ilerleyen bir liste ister.
     * Hata kayıtlarını atlar, ardışık aynı roldeki mesajları birleştirir.
     */
    public static function buildMessages(array $history): array
    {
        $out = [];
        foreach ($history as $m) {
            $role = $m['role'];
            if (!in_array($role, ['user', 'assistant'], true) || trim((string) $m['content']) === '') {
                continue;
            }
            $last = array_key_last($out);
            if ($last !== null && $out[$last]['role'] === $role) {
                $out[$last]['content'][0]['text'] .= "\n\n" . $m['content'];
            } else {
                $out[] = ['role' => $role, 'content' => [['text' => (string) $m['content']]]];
            }
        }
        while ($out && $out[0]['role'] !== 'user') {
            array_shift($out);
        }
        return $out;
    }

    public static function buildRequest(
        string $modelId,
        array $messages,
        ?string $system,
        ?int $maxTokens,
        ?float $temperature,
        ?float $topP,
    ): array {
        $req = ['modelId' => $modelId, 'messages' => $messages];
        if ($system !== null && trim($system) !== '') {
            $req['system'] = [['text' => $system]];
        }
        $inf = [];
        if ($maxTokens) {
            $inf['maxTokens'] = $maxTokens;
        }
        // Bazı yeni modeller sampling parametrelerini reddediyor; yalnızca verilirse gönder.
        if ($temperature !== null) {
            $inf['temperature'] = $temperature;
        }
        if ($topP !== null) {
            $inf['topP'] = $topP;
        }
        if ($inf) {
            $req['inferenceConfig'] = $inf;
        }
        return $req;
    }

    public static function converse(array $req): array
    {
        $resp = self::runtime()->converse($req);
        $blocks = $resp['output']['message']['content'] ?? [];
        $text = '';
        $reasoning = '';
        foreach ($blocks as $b) {
            $text .= $b['text'] ?? '';
            $reasoning .= $b['reasoningContent']['reasoningText']['text'] ?? '';
        }
        return [
            'text' => $text,
            'reasoning' => $reasoning !== '' ? $reasoning : null,
            'stop_reason' => $resp['stopReason'] ?? null,
            'input_tokens' => $resp['usage']['inputTokens'] ?? null,
            'output_tokens' => $resp['usage']['outputTokens'] ?? null,
            'latency_ms' => $resp['metrics']['latencyMs'] ?? null,
        ];
    }

    /**
     * [tip, veri] çiftleri üretir: ['text', string] | ['reasoning', string] | ['stop', ?string] | ['usage', array]
     */
    public static function converseStream(array $req): \Generator
    {
        $resp = self::runtime()->converseStream($req);
        foreach ($resp['stream'] as $event) {
            if (isset($event['contentBlockDelta'])) {
                $delta = $event['contentBlockDelta']['delta'] ?? [];
                if (isset($delta['text'])) {
                    yield ['text', $delta['text']];
                } elseif (($delta['reasoningContent']['text'] ?? '') !== '') {
                    yield ['reasoning', $delta['reasoningContent']['text']];
                }
            } elseif (isset($event['messageStop'])) {
                yield ['stop', $event['messageStop']['stopReason'] ?? null];
            } elseif (isset($event['metadata'])) {
                $md = $event['metadata'];
                yield ['usage', [
                    'input_tokens' => $md['usage']['inputTokens'] ?? null,
                    'output_tokens' => $md['usage']['outputTokens'] ?? null,
                    'latency_ms' => $md['metrics']['latencyMs'] ?? null,
                ]];
            } else {
                foreach ([
                    'internalServerException', 'modelStreamErrorException', 'validationException',
                    'throttlingException', 'serviceUnavailableException',
                ] as $key) {
                    if (isset($event[$key])) {
                        throw new \RuntimeException("$key: " . ($event[$key]['message'] ?? ''));
                    }
                }
            }
        }
    }
}
