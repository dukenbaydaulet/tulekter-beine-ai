<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Keeps a log of every PixVerse generation on its material (materials.credit_log)
 * and fills in what each one cost from `pixverse account usage`.
 */
class PixverseCredits
{
    /**
     * Log the generation whose receipt sits in the given directory. Missing receipts are ignored.
     */
    public function record(int $materialId, string $directory, string $kind, ?string $slot = null, string $account = PixverseAccounts::PHOTO): bool
    {
        $receipt = $directory.'/receipt.json';
        if (! is_file($receipt)) {
            return false;
        }
        $data = json_decode(File::get($receipt), true) ?: [];
        $assetId = $data[$kind.'_id'] ?? $data['data'][$kind.'_id'] ?? $data['id'] ?? null;
        if (! $assetId) {
            return false;
        }

        return DB::transaction(function () use ($materialId, $assetId, $kind, $slot, $data, $account) {
            $log = self::log(DB::table('materials')->where('id', $materialId)->lockForUpdate()->value('credit_log'));
            if (collect($log)->contains('asset_id', (string) $assetId)) {
                return false;
            }
            $log[] = [
                'asset_id' => (string) $assetId,
                'kind' => $kind,
                'slot' => $slot,
                'model' => $data['model'] ?? null,
                'account' => $account,
                'credits' => null,
                'created_at' => isset($data['created_at']) ? Carbon::parse($data['created_at'])->toIso8601String() : now()->toIso8601String(),
            ];

            return (bool) DB::table('materials')->where('id', $materialId)->update(['credit_log' => json_encode($log, JSON_THROW_ON_ERROR)]);
        });
    }

    /**
     * Log generations made before the log existed, from receipts already on disk.
     */
    public function scan(): int
    {
        $root = Storage::disk('local')->path('projects');
        if (! is_dir($root)) {
            return 0;
        }
        $materials = DB::table('materials')->pluck('project_id', 'id');
        $logged = 0;
        foreach (File::allFiles($root) as $file) {
            if ($file->getFilename() !== 'receipt.json') {
                continue;
            }
            $parts = explode('/', str_replace('\\', '/', $file->getRelativePath()));
            $materialId = (int) ($parts[2] ?? 0);
            if (! $materials->has($materialId) || (int) $materials[$materialId] !== (int) $parts[0]) {
                continue;
            }
            if (($parts[1] ?? null) === 'enhanced' && isset($parts[4])) {
                $logged += (int) $this->record($materialId, $file->getPath(), 'image', $parts[4]);
            } elseif (($parts[1] ?? null) === 'clips') {
                $logged += (int) $this->record($materialId, $file->getPath(), 'video');
            }
        }

        return $logged;
    }

    /**
     * Fill in credits for logged generations that have none yet. Returns how many were updated.
     */
    public function sync(int $maxPages = 30): int
    {
        $wanted = collect();
        $byAccount = [];
        foreach (DB::table('materials')->whereNotNull('credit_log')->get(['id', 'credit_log']) as $material) {
            foreach (self::log($material->credit_log) as $entry) {
                if ($entry['credits'] === null) {
                    $wanted[$entry['asset_id']] = $material->id;
                    $account = $entry['account'] ?? PixverseAccounts::PHOTO;
                    $created = Carbon::parse($entry['created_at']);
                    $byAccount[$account] ??= ['ids' => [], 'oldest' => $created];
                    $byAccount[$account]['ids'][] = $entry['asset_id'];
                    $byAccount[$account]['oldest'] = $created->lt($byAccount[$account]['oldest']) ? $created : $byAccount[$account]['oldest'];
                }
            }
        }
        $found = [];
        $accounts = app(PixverseAccounts::class);
        foreach ($byAccount as $account => $pending) {
            $token = $accounts->token($account);
            if ($token === null) {
                continue;
            }
            $missing = array_flip($pending['ids']);
            for ($page = 1; $page <= $maxPages && $missing; $page++) {
                $items = $this->usagePage($page, $token);
                foreach ($items as $item) {
                    $assetId = (string) ($item['video_id'] ?? $item['image_id'] ?? '');
                    if (isset($missing[$assetId])) {
                        $found[$assetId] = abs((int) ($item['credits'] ?? 0));
                        unset($missing[$assetId]);
                    }
                }
                $last = end($items);
                if (count($items) < 100 || ($last && isset($last['create_time']) && Carbon::parse($last['create_time'])->lt($pending['oldest']->copy()->subDay()))) {
                    break;
                }
            }
        }
        foreach (collect($found)->groupBy(fn ($credits, $assetId) => $wanted[$assetId], true) as $materialId => $costs) {
            DB::transaction(function () use ($materialId, $costs) {
                $log = self::log(DB::table('materials')->where('id', $materialId)->lockForUpdate()->value('credit_log'));
                foreach ($log as &$entry) {
                    if ($entry['credits'] === null && $costs->has($entry['asset_id'])) {
                        $entry['credits'] = $costs[$entry['asset_id']];
                    }
                }
                DB::table('materials')->where('id', $materialId)->update(['credit_log' => json_encode($log, JSON_THROW_ON_ERROR)]);
            });
        }

        return count($found);
    }

    /**
     * Totals for one material's log.
     *
     * @return array{image: int, video: int, generations: int, pending: int}|null
     */
    public static function summary(?string $creditLog): ?array
    {
        $log = collect(self::log($creditLog));
        if ($log->isEmpty()) {
            return null;
        }

        return [
            'image' => (int) $log->where('kind', 'image')->sum('credits'),
            'video' => (int) $log->where('kind', 'video')->sum('credits'),
            'generations' => $log->count(),
            'pending' => $log->whereNull('credits')->count(),
        ];
    }

    /**
     * @return list<array{asset_id: string, kind: string, slot: ?string, model: ?string, account?: string, credits: ?int, created_at: string}>
     */
    private static function log(?string $creditLog): array
    {
        return json_decode((string) $creditLog, true) ?: [];
    }

    /**
     * One page of credit consumption records, newest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function usagePage(int $page, ?string $token = null): array
    {
        $process = StudioPhoto::pixverse(['account', 'usage', '--type', 'used', '--limit', '100', '--page', (string) $page, '--json'], $token);
        $process->setTimeout(60)->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('PixVerse usage unavailable: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['items'] ?? [];
    }
}
