<?php

namespace App\Jobs;

use App\Exceptions\PixverseException;
use App\Services\GenerationSettings;
use App\Services\OpenAiUsage;
use App\Services\PixverseAccounts;
use App\Services\PixverseCredits;
use App\Services\StudioMedia;
use App\Services\StudioPhoto;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class EnhanceMaterial implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 7200;

    public function __construct(public int $materialId, public string $attempt, public ?string $correction = null, public array $slots = ['file', 'second'], public bool $makeClip = false) {}

    public function handle(StudioPhoto $studio, PixverseCredits $credits): void
    {
        $query = DB::table('materials')->where('id', $this->materialId);
        if (! (clone $query)->exists()) {
            return;
        }
        if (! $this->makeClip) {
            $this->handlePhotos($studio, $credits);

            return;
        }
        if (! (clone $query)->where('photo_state', 'queued')->update(['photo_state' => 'processing'])) {
            return;
        }
        $item = $query->firstOrFail();
        $settings = GenerationSettings::forProject($item->project_id);
        $disk = Storage::disk('local');
        if ($this->makeClip) {
            $paths = [$item->enhanced_file];
            if ($item->category === 'people' || $item->second) {
                $paths[] = $item->enhanced_second;
            }
            $photos = [];
            foreach ($paths as $path) {
                if (! StudioMedia::exists($path)) {
                    throw new \RuntimeException('Enhanced photo is missing.');
                }
                $photos[] = StudioMedia::locate($path);
            }
            $query->update(['photo_state' => 'animating']);
            $dir = "projects/{$item->project_id}/clips/{$item->id}/{$this->attempt}";
            $account = app(PixverseAccounts::class)->resolve($settings['video']['account']);
            try {
                $result = $studio->asset($studio->motion($item->category, $photos, $settings['video']), $disk->path($dir), 'video', $account['token']);
            } finally {
                $this->logCredits($credits, $item, $disk->path($dir), 'video', null, $account['id']);
            }
            $clip = StudioMedia::isRemote($result) ? $result : $dir.'/'.str_replace('\\', '/', substr($result, strlen($disk->path($dir)) + 1));
            $query->update(['clip' => $clip, 'photo_state' => 'ready']);

            return;
        }
    }

    /**
     * Restore the photos this job was given. Each photo of a card has its own job, so the photos of one card are
     * generated side by side; the job that finishes the card's last photo settles its state.
     */
    private function handlePhotos(StudioPhoto $studio, PixverseCredits $credits): void
    {
        $disk = Storage::disk('local');
        foreach ($this->slots as $slot) {
            if (! $this->claim($slot)) {
                continue;
            }
            $item = DB::table('materials')->where('id', $this->materialId)->first();
            if (! $item) {
                return;
            }
            $settings = GenerationSettings::forProject($item->project_id);
            $account = app(PixverseAccounts::class)->resolve($settings['photo']['account']);
            try {
                [$note, $approved] = $this->restoreSlot($studio, $credits, $item, $slot, $settings, $account, $disk);
            } finally {
                OpenAiUsage::record($item->id, $studio->takeUsage());
            }
            $this->finish($slot, $note, $approved ? 'done' : 'rejected');
        }
    }

    /**
     * @param  array{photo: array<string, mixed>, video: array<string, mixed>}  $settings
     * @param  array{id: string, token: ?string}  $account
     * @return array{0: string, 1: bool}
     */
    private function restoreSlot(StudioPhoto $studio, PixverseCredits $credits, object $item, string $slot, array $settings, array $account, FilesystemAdapter $disk): array
    {
        $source = $item->{$slot};
        if (! $source) {
            return ['', true];
        }
        $dir = "projects/{$item->project_id}/enhanced/{$item->id}/{$this->attempt}/$slot";
        $original = StudioMedia::locate($source);
        try {
            $result = $studio->restore($original, $item->category, $disk->path($dir), $this->correction, $settings['photo'], $account['token']);
        } finally {
            $this->logCredits($credits, $item, $disk->path($dir), 'image', $slot, $account['id']);
        }
        $review = $studio->review($original, $result, $item->category, $settings['photo']['aspect_ratio'] !== 'auto' ? $settings['photo']['aspect_ratio'] : null);
        if ($review['approved']) {
            $relative = StudioMedia::isRemote($result) ? $result : $dir.'/'.str_replace('\\', '/', substr($result, strlen($disk->path($dir)) + 1));
            DB::table('materials')->where('id', $item->id)->update(['enhanced_'.$slot => $relative]);
        }

        return [(string) $review['note'], (bool) $review['approved']];
    }

    /**
     * Take a waiting photo of the card for this worker. Jobs queued before photos had their own jobs carry both slots
     * and no pending list; they are adopted here.
     */
    private function claim(string $slot): bool
    {
        return DB::transaction(function () use ($slot) {
            $row = DB::table('materials')->where('id', $this->materialId)->lockForUpdate()->first();
            if (! $row) {
                return false;
            }
            $pending = json_decode($row->pending_slots ?? 'null', true);
            if ($pending === null && $row->photo_state === 'queued') {
                $pending = array_values($this->slots);
            }
            $status = json_decode($row->slot_status ?? '[]', true) ?: [];
            if (! in_array($slot, $pending ?? [], true) || ($status[$slot]['state'] ?? null) === 'processing') {
                return false;
            }
            $status[$slot] = ['state' => 'processing'];
            DB::table('materials')->where('id', $this->materialId)->update(['photo_state' => 'processing', 'pending_slots' => json_encode($pending), 'slot_status' => json_encode($status)]);

            return true;
        });
    }

    /**
     * Record how a photo ended. When it was the card's last one, settle the card: failed or rejected when any photo
     * was, otherwise ready when every photo has an enhanced version, partial when not.
     */
    private function finish(string $slot, string $note, string $outcome): void
    {
        DB::transaction(function () use ($slot, $note, $outcome) {
            $row = DB::table('materials')->where('id', $this->materialId)->lockForUpdate()->first();
            if (! $row) {
                return;
            }
            $pending = array_values(array_diff(json_decode($row->pending_slots ?? '[]', true) ?: [], [$slot]));
            $status = json_decode($row->slot_status ?? '[]', true) ?: [];
            $status[$slot] = ['state' => $outcome, 'note' => $note];
            $notes = implode("\n", array_filter(array_map(fn ($name) => $status[$name]['note'] ?? '', ['file', 'second'])));
            if ($pending) {
                $running = collect($pending)->contains(fn ($name) => ($status[$name]['state'] ?? null) === 'processing');
                DB::table('materials')->where('id', $this->materialId)->update(['photo_state' => $running ? 'processing' : 'queued', 'pending_slots' => json_encode($pending), 'slot_status' => json_encode($status), 'review_note' => $notes ?: null]);

                return;
            }
            $outcomes = array_column($status, 'state');
            $complete = $row->enhanced_file && (! $row->second || $row->enhanced_second);
            $state = match (true) {
                in_array('failed', $outcomes, true) => 'failed',
                in_array('rejected', $outcomes, true) => 'rejected',
                default => $complete ? 'ready' : 'partial',
            };
            DB::table('materials')->where('id', $this->materialId)->update(['photo_state' => $state, 'pending_slots' => null, 'slot_status' => json_encode($status), 'review_note' => $notes ?: null]);
        });
    }

    /**
     * Log the generation and look up its cost. Bookkeeping must never fail the job.
     */
    private function logCredits(PixverseCredits $credits, object $item, string $directory, string $kind, ?string $slot = null, string $account = PixverseAccounts::PHOTO): void
    {
        try {
            $credits->record($item->id, $directory, $kind, $slot, $account);
            $credits->sync(3);
        } catch (Throwable $error) {
            report($error);
        }
    }

    public function failed(?Throwable $error): void
    {
        if ($this->makeClip) {
            DB::table('materials')->where('id', $this->materialId)->update(['photo_state' => 'failed', 'review_note' => self::failureReason($error)]);

            return;
        }
        foreach ($this->slots as $slot) {
            $this->finish($slot, self::failureReason($error), 'failed');
        }
    }

    /**
     * Explain in Kazakh why processing stopped, so the admin knows what to fix.
     */
    public static function failureReason(?Throwable $error): string
    {
        $message = $error?->getMessage() ?? '';

        if ($error instanceof RequestException) {
            $status = $error->response->status();
            $body = strtolower($error->response->body());

            return match (true) {
                $status === 429 && (str_contains($body, 'insufficient_quota') || str_contains($body, 'credits')) => 'OpenAI балансы бітті. platform.openai.com → Billing бөлімінде кредит толтырып, өңдеуді қайта іске қосыңыз.',
                $status === 429 => 'OpenAI сұрау лимиті асып кетті. Бірнеше минуттан кейін қайталап көріңіз.',
                $status === 401 => 'OpenAI кілті жарамсыз. .env файлындағы OPENAI_API_KEY мәнін тексеріңіз.',
                $status === 403 => 'OpenAI кілтіне бұл модельге рұқсат жоқ. Аккаунт пен модель баптауын тексеріңіз.',
                $status >= 500 => 'OpenAI серверінде уақытша ақау (HTTP '.$status.'). Кейінірек қайталап көріңіз.',
                default => 'OpenAI сұрауы қабылданбады (HTTP '.$status.').',
            };
        }

        if (str_contains($message, 'SSL certificate')) {
            return 'OpenAI-ға қауіпсіз байланыс орнамады: PHP-де SSL сертификаттары (curl.cainfo) бапталмаған.';
        }

        if ($error instanceof ConnectionException || str_contains($message, 'cURL error')) {
            return 'OpenAI-ға қосыла алмадық. Интернет байланысын тексеріп, қайталап көріңіз.';
        }

        if (str_contains($message, 'OPENAI_API_KEY')) {
            return 'OpenAI кілті орнатылмаған. .env файлына OPENAI_API_KEY қосыңыз.';
        }

        if ($error instanceof PixverseException || str_contains($message, 'PixVerse')) {
            $output = strtolower($message);
            preg_match('/"error"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $message, $match);
            $detail = isset($match[1]) ? trim(preg_replace('/\s+/', ' ', stripslashes(str_replace('\\n', ' ', $match[1])))) : '';

            return match (true) {
                str_contains($output, 'credit') || str_contains($output, 'balance') || str_contains($output, 'insufficient') => 'PixVerse балансы бітті. Кредит толтырыңыз немесе баптаулардан релакс-режимді қосыңыз.',
                str_contains($output, 'access key is invalid') || str_contains($output, 'not logged in') || str_contains($output, 'unauthorized') => 'PixVerse токені жарамсыз немесе аккаунт қосылмаған. «⚡ PixVerse аккаунттары» бетінде токенді тексеріңіз.',
                str_contains($output, 'relax') => 'Бұл аккаунтта релакс-режим қолжетімсіз. Баптаулардан релакс-режимді өшіріңіз немесе басқа аккаунт токенін қойыңыз.',
                $detail !== '' => 'PixVerse қатесі: '.mb_strimwidth($detail, 0, 300, '…'),
                default => 'PixVerse өңдеуі аяқталмады. PixVerse токенін және балансын тексеріңіз.',
            };
        }

        if ($error instanceof MaxAttemptsExceededException || $error instanceof TimeoutExceededException) {
            return 'Өңдеу тым ұзаққа созылып, тоқтатылды. Қайталап көріңіз.';
        }

        return 'Өңдеу аяқталмады. OpenAI кілтін, PixVerse сессиясын және балансын тексеріңіз.';
    }
}
