<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * OpenAI tokens spent on each material (prompt writing and quality review), with an estimated price in US dollars.
 * The price is worked out when the call is made, from the per-model rates in config/studio.php.
 */
class OpenAiUsage
{
    /**
     * Estimated price of one call, or null when the model has no rate configured.
     */
    public static function cost(string $model, int $input, int $cached, int $output): ?float
    {
        $rates = config('studio.openai_prices')[$model] ?? null;
        if (! $rates) {
            // A dated snapshot such as gpt-4.1-mini-2025-04-14 uses the rates of its longest matching family name.
            $family = collect(array_keys(config('studio.openai_prices')))
                ->filter(fn ($name) => str_starts_with($model, $name.'-'))
                ->sortByDesc(fn ($name) => strlen($name))
                ->first();
            $rates = $family ? config('studio.openai_prices')[$family] : null;
        }
        if (! $rates) {
            return null;
        }

        return (($input - $cached) * $rates['input'] + $cached * ($rates['cached'] ?? $rates['input']) + $output * $rates['output']) / 1_000_000;
    }

    /**
     * Add the calls made while processing a material to its running total.
     *
     * @param  array{calls?: int, input_tokens?: int, cached_tokens?: int, output_tokens?: int, cost_usd?: ?float}  $usage
     */
    public static function record(int $materialId, array $usage): void
    {
        if (($usage['calls'] ?? 0) === 0) {
            return;
        }
        DB::transaction(function () use ($materialId, $usage) {
            $current = self::decode(DB::table('materials')->where('id', $materialId)->lockForUpdate()->value('openai_usage'));
            $total = [
                'calls' => $current['calls'] + $usage['calls'],
                'input_tokens' => $current['input_tokens'] + ($usage['input_tokens'] ?? 0),
                'cached_tokens' => $current['cached_tokens'] + ($usage['cached_tokens'] ?? 0),
                'output_tokens' => $current['output_tokens'] + ($usage['output_tokens'] ?? 0),
                'cost_usd' => round($current['cost_usd'] + ($usage['cost_usd'] ?? 0), 6),
                'unpriced' => $current['unpriced'] || ($usage['unpriced'] ?? false),
            ];
            DB::table('materials')->where('id', $materialId)->update(['openai_usage' => json_encode($total)]);
        });
    }

    /**
     * @return array{calls: int, input_tokens: int, cached_tokens: int, output_tokens: int, cost_usd: float, unpriced: bool}
     */
    public static function decode(?string $json): array
    {
        $usage = json_decode((string) $json, true) ?: [];

        return [
            'calls' => (int) ($usage['calls'] ?? 0),
            'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
            'cached_tokens' => (int) ($usage['cached_tokens'] ?? 0),
            'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            'cost_usd' => (float) ($usage['cost_usd'] ?? 0),
            'unpriced' => (bool) ($usage['unpriced'] ?? false),
        ];
    }
}
