<?php

declare(strict_types=1);

namespace App;

/**
 * Token kullanımından tahmini Bedrock maliyeti.
 * Python sürümündeki app/prices.py (lookup) ve app/costs.py (report) ile aynı hesabı,
 * aynı JSON biçiminde döndürür. Fiyat dosyası pricing/bedrock-prices.json, Python'daki
 * "python -m app.prices update" komutuyla üretilir; PHP yalnızca okur.
 */
final class Costs
{
    private const REGION_PREFIXES = ['us', 'eu', 'apac', 'global', 'jp', 'au', 'ca', 'us-gov', 'sa', 'mx'];
    private static ?array $prices = null;

    public static function prices(): array
    {
        if (self::$prices === null) {
            $file = getenv('PRICES_FILE') ?: '/pricing/bedrock-prices.json';
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$prices = is_array($data) ? $data : ['models' => [], 'region' => null, 'generated_at' => null];
        }
        return self::$prices;
    }

    /** 'us.anthropic.claude-x' -> 'anthropic.claude-x' */
    public static function baseId(string $modelId): string
    {
        $parts = explode('.', $modelId, 2);
        return count($parts) === 2 && $parts[1] !== '' && in_array(strtolower($parts[0]), self::REGION_PREFIXES, true)
            ? $parts[1] : $modelId;
    }

    /** Etkin fiyat: elle girilen > AWS listesi (tam ID) > AWS listesi (bölge öneki olmadan). */
    public static function lookup(?string $modelId, array $overrides): ?array
    {
        if ($modelId === null || $modelId === '') {
            return null;
        }
        if (isset($overrides[$modelId])) {
            $o = $overrides[$modelId];
            return ['input_per_mtok' => (float) $o['input_per_mtok'], 'output_per_mtok' => (float) $o['output_per_mtok'], 'source' => 'manual'];
        }
        $models = self::prices()['models'] ?? [];
        $p = $models[$modelId] ?? $models[self::baseId($modelId)] ?? null;
        if ($p) {
            return ['input_per_mtok' => (float) $p['input_per_mtok'], 'output_per_mtok' => (float) $p['output_per_mtok'], 'source' => 'aws'];
        }
        return null;
    }

    private static function emptyBucket(): array
    {
        return ['requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cost' => 0.0];
    }

    private static function add(array &$b, int $in, int $out, float $cost): void
    {
        $b['requests']++;
        $b['input_tokens'] += $in;
        $b['output_tokens'] += $out;
        $b['cost'] += $cost;
    }

    public static function report(?float $start, ?float $end): array
    {
        $overrides = Db::priceOverrides();
        $priceData = self::prices();
        $rows = Db::usageRows($start, $end);

        $totals = self::emptyBucket() + ['unpriced_requests' => 0];
        $unpriced = [];
        $byDay = $byModel = $byConv = $bySess = [];
        $priceCache = [];

        foreach ($rows as $r) {
            $mid = $r['model_id'];
            if (!array_key_exists($mid, $priceCache)) {
                $priceCache[$mid] = self::lookup($mid, $overrides);
            }
            $p = $priceCache[$mid];
            $in = (int) ($r['input_tokens'] ?? 0);
            $out = (int) ($r['output_tokens'] ?? 0);
            if ($p) {
                $cost = $in / 1e6 * $p['input_per_mtok'] + $out / 1e6 * $p['output_per_mtok'];
            } else {
                $cost = 0.0;
                $totals['unpriced_requests']++;
                $unpriced[$mid] = true;
            }
            $ts = (float) $r['created_at'];

            self::add($totals, $in, $out, $cost);

            $day = gmdate('Y-m-d', (int) floor($ts));
            $byDay[$day] ??= ['day' => $day] + self::emptyBucket();
            self::add($byDay[$day], $in, $out, $cost);

            $byModel[$mid] ??= ['model_id' => $mid, 'price' => $p] + self::emptyBucket();
            self::add($byModel[$mid], $in, $out, $cost);

            $ck = (string) ($r['conversation_id'] ?? '');
            $byConv[$ck] ??= [
                'id' => $r['conversation_id'],
                'title' => $r['conversation_title'],          // null -> konuşma silinmiş
                'deleted' => $r['conversation_title'] === null,
                'models' => [],
                'first_at' => $ts,
                'last_at' => $ts,
            ] + self::emptyBucket();
            self::add($byConv[$ck], $in, $out, $cost);
            $byConv[$ck]['last_at'] = $ts;
            if (!in_array($mid, $byConv[$ck]['models'], true)) {
                $byConv[$ck]['models'][] = $mid;
            }

            $sid = $r['auth_session'];
            $sk = (string) ($sid ?? '');
            $bySess[$sk] ??= [
                'id' => $sid,
                'kind' => !$sid ? 'unknown' : ($sid === 'api-key' ? 'api-key' : 'login'),
                'username' => $r['session_username'],
                'ip' => $r['session_ip'],
                'user_agent' => $r['session_user_agent'],
                'started_at' => $r['session_started_at'] === null ? null : (float) $r['session_started_at'],
                'first_at' => $ts,
                'last_at' => $ts,
            ] + self::emptyBucket();
            self::add($bySess[$sk], $in, $out, $cost);
            $bySess[$sk]['last_at'] = $ts;
        }

        $finish = static function (array $items): array {
            foreach ($items as &$it) {
                if (isset($it['models'])) {
                    sort($it['models'], SORT_STRING);
                }
            }
            return array_values($items);
        };

        ksort($byDay, SORT_STRING);
        usort($byModel, fn ($a, $b) => [$b['cost'], $a['model_id']] <=> [$a['cost'], $b['model_id']]);
        usort($byConv, fn ($a, $b) => [$b['last_at'], (string) $a['id']] <=> [$a['last_at'], (string) $b['id']]);
        usort($bySess, fn ($a, $b) => [$b['last_at'], (string) $a['id']] <=> [$a['last_at'], (string) $b['id']]);

        $models = array_keys($unpriced);
        sort($models, SORT_STRING);
        $totals['unpriced_models'] = $models;

        return [
            'currency' => 'USD',
            'range' => ['from' => $start, 'to' => $end],
            'prices' => [
                'region' => $priceData['region'] ?? null,
                'generated_at' => $priceData['generated_at'] ?? null,
                'source' => $priceData['source'] ?? null,
            ],
            'totals' => $totals,
            'by_day' => $finish($byDay),
            'by_model' => $finish($byModel),
            'by_conversation' => $finish($byConv),
            'by_session' => $finish($bySess),
        ];
    }

    public static function priceTable(): array
    {
        $d = self::prices();
        $overrides = [];
        foreach (Db::priceOverrides() as $k => $v) {
            $overrides[$k] = [
                'input_per_mtok' => (float) $v['input_per_mtok'],
                'output_per_mtok' => (float) $v['output_per_mtok'],
                'updated_at' => (float) $v['updated_at'],
            ];
        }
        return [
            'region' => $d['region'] ?? null,
            'generated_at' => $d['generated_at'] ?? null,
            'source' => $d['source'] ?? null,
            'note' => $d['note'] ?? null,
            'unit' => 'USD / 1M token',
            'models' => (object) ($d['models'] ?? []),
            'unmatched' => $d['unmatched'] ?? [],
            'overrides' => (object) $overrides,
        ];
    }
}
