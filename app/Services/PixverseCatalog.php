<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Models and their options, read from the installed PixVerse CLI (`pixverse capabilities`).
 */
class PixverseCatalog
{
    /**
     * @return array{image: list<array{id: string, name: string, qualities: list<string>, ratios: list<string>}>, video: list<array{id: string, name: string, qualities: list<string>, ratios: list<string>, durations: list<int>}>, template_qualities: list<string>}
     */
    public function all(): array
    {
        if ($cached = Cache::get('pixverse-catalog-v1')) {
            return $cached;
        }
        $catalog = [
            'image' => $this->models('image'),
            'video' => $this->models('video'),
            'template_qualities' => $this->templateQualities(),
        ];
        if ($catalog['image'] && $catalog['video']) {
            Cache::put('pixverse-catalog-v1', $catalog, now()->addHours(12));
        }

        return $catalog;
    }

    /**
     * @return list<array{id: string, name: string, qualities: list<string>, ratios: list<string>, durations?: list<int>}>
     */
    private function models(string $mode): array
    {
        $capability = $this->run(['capabilities', 'create', $mode, '--json'])['capability'] ?? [];
        $models = [];
        foreach ($capability['models'] ?? [] as $model) {
            $parameters = $model['parameters'] ?? [];
            $entry = [
                'id' => $model['id'],
                'name' => $model['display_name'] ?? $model['id'],
                'qualities' => $parameters['quality']['enum'] ?? [],
                'ratios' => array_values(array_diff($parameters['aspect_ratio']['enum'] ?? [], ['auto'])),
            ];
            if ($mode === 'video') {
                $entry['durations'] = array_values(array_filter($parameters['duration']['enum'] ?? [], fn ($seconds) => $seconds > 0));
            }
            $models[] = $entry;
        }

        return $models;
    }

    /**
     * @return list<string>
     */
    private function templateQualities(): array
    {
        return $this->run(['template', 'info', (string) config('studio.growup'), '--json'])['qualities'] ?? [];
    }

    private function run(array $arguments): array
    {
        try {
            $process = StudioPhoto::pixverse($arguments);
            $process->setTimeout(60)->mustRun();

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            Log::warning('PixVerse catalog unavailable: '.$error->getMessage());

            return [];
        }
    }
}
