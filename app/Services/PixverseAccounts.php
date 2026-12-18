<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * PixVerse accounts added by an admin, each with a name and a token. One account is the default for photos and one
 * for videos; projects may pick others. Tokens are kept encrypted with APP_KEY in the pixverse_accounts table, or in a
 * private file while that table does not exist yet.
 */
class PixverseAccounts
{
    /**
     * Alias for "the default photo account", kept for project settings and credit logs written before accounts had ids.
     */
    public const PHOTO = 'photo';

    private ?array $state = null;

    public static function table(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasTable('pixverse_accounts');
    }

    public static function file(): string
    {
        return storage_path('app/private/pixverse/accounts.json');
    }

    /**
     * @return array{active_photo: ?string, active_video: ?string, accounts: list<array{id: string, name: string, token: string, username: string, added_at: string}>}
     */
    private function load(): array
    {
        if ($this->state !== null) {
            return $this->state;
        }
        if (self::table()) {
            $rows = DB::table('pixverse_accounts')->orderBy('created_at')->orderBy('id')->get();

            return $this->state = [
                'active_photo' => $rows->firstWhere('is_photo', true)?->id,
                'active_video' => $rows->firstWhere('is_video', true)?->id,
                'accounts' => $rows->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'token' => Crypt::decryptString($row->token), 'username' => (string) $row->username, 'added_at' => (string) $row->created_at])->all(),
            ];
        }

        return $this->state = self::readFile();
    }

    /**
     * Accounts saved in the private file (used before the table existed).
     *
     * @return array{active_photo: ?string, active_video: ?string, accounts: list<array<string, string>>}
     */
    public static function readFile(): array
    {
        $state = is_file(self::file()) ? json_decode(Crypt::decryptString(File::get(self::file())), true, flags: JSON_THROW_ON_ERROR) : [];
        $accounts = array_map(fn ($account) => $account + ['name' => $account['username'] ?? 'PixVerse'], $state['accounts'] ?? []);

        return ['active_photo' => $state['active_photo'] ?? null, 'active_video' => ($state['active_video'] ?? null) === self::PHOTO ? null : ($state['active_video'] ?? null), 'accounts' => $accounts];
    }

    private function save(array $state): void
    {
        $this->state = null;
        if (! self::table()) {
            File::ensureDirectoryExists(dirname(self::file()));
            File::replace(self::file(), Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR)));

            return;
        }
        DB::transaction(function () use ($state) {
            $ids = array_column($state['accounts'], 'id');
            DB::table('pixverse_accounts')->whereNotIn('id', $ids ?: [''])->delete();
            foreach ($state['accounts'] as $account) {
                DB::table('pixverse_accounts')->updateOrInsert(['id' => $account['id']], [
                    'name' => $account['name'],
                    'token' => Crypt::encryptString($account['token']),
                    'username' => $account['username'],
                    'is_photo' => $account['id'] === $state['active_photo'],
                    'is_video' => $account['id'] === $state['active_video'],
                    'created_at' => $account['added_at'],
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * @return list<array{id: string, name: string, token: string, username: string, added_at: string}>
     */
    public function saved(): array
    {
        return $this->load()['accounts'];
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_column($this->saved(), 'id');
    }

    /**
     * Default account for photos: the one marked by the admin, otherwise the first added.
     */
    public function photoId(): ?string
    {
        $state = $this->load();

        return in_array($state['active_photo'], $this->ids(), true) ? $state['active_photo'] : ($this->ids()[0] ?? null);
    }

    /**
     * Default account for videos: the one marked by the admin, otherwise the photo account.
     */
    public function videoId(): ?string
    {
        $state = $this->load();

        return in_array($state['active_video'], $this->ids(), true) ? $state['active_video'] : $this->photoId();
    }

    /**
     * Token for an account id from settings or a credit log, or null when the account is gone.
     */
    public function token(?string $id): ?string
    {
        if ($id === null || $id === self::PHOTO) {
            $id = $this->photoId();
        }

        return collect($this->saved())->firstWhere('id', $id)['token'] ?? null;
    }

    /**
     * An account chosen in project settings, falling back to the default photo account when it was removed.
     *
     * @return array{id: string, token: ?string}
     */
    public function resolve(?string $id): array
    {
        if ($id !== null && in_array($id, $this->ids(), true)) {
            return ['id' => $id, 'token' => $this->token($id)];
        }
        $default = $this->photoId();

        return ['id' => $default ?? self::PHOTO, 'token' => $this->token($default)];
    }

    /**
     * @return array{id: string, token: ?string}
     */
    public function video(): array
    {
        return $this->resolve($this->videoId());
    }

    /**
     * Every account with its name and balance, for pickers.
     *
     * @return list<array{id: string, name: string, username: string, plan: string, credits: ?int, photo: bool, video: bool}>
     */
    public function options(): array
    {
        $photo = $this->photoId();
        $video = $this->videoId();

        return array_map(function ($account) use ($photo, $video) {
            $info = $this->info($account['id']);

            return [
                'id' => $account['id'],
                'name' => $account['name'],
                'username' => $info['username'] ?? $account['username'],
                'plan' => $info['plan'] ?? '',
                'credits' => $info['credits'] ?? null,
                'photo' => $account['id'] === $photo,
                'video' => $account['id'] === $video,
            ];
        }, $this->saved());
    }

    /**
     * Verify a token with PixVerse and save it under the admin's name. Adding the same token again renames it.
     *
     * @return array{id: string, username: string}
     */
    public function add(string $name, string $token): array
    {
        $token = trim($token);
        $info = $this->fetchInfo($token);
        if (! isset($info['username'])) {
            throw new RuntimeException($info['error'] ?? self::TOKEN_REJECTED);
        }
        $state = $this->load();
        $id = substr(hash('sha256', $token), 0, 12);
        $existing = collect($state['accounts'])->firstWhere('id', $id);
        $state['accounts'] = array_values(array_filter($state['accounts'], fn ($account) => $account['id'] !== $id));
        // Accounts are listed in the order they were added; keep timestamps distinct even when added within one second.
        $latest = collect($state['accounts'])->max('added_at');
        $now = now()->toDateTimeString();
        $addedAt = $existing['added_at'] ?? ($latest && $now <= $latest ? Carbon::parse($latest)->addSecond()->toDateTimeString() : $now);
        $state['accounts'][] = ['id' => $id, 'name' => trim($name), 'token' => $token, 'username' => $info['username'], 'added_at' => $addedAt];
        $this->save($state);
        Cache::forget('pixverse-account-'.$id);

        return ['id' => $id, 'username' => $info['username']];
    }

    public function remove(string $id): void
    {
        $state = $this->load();
        $state['accounts'] = array_values(array_filter($state['accounts'], fn ($account) => $account['id'] !== $id));
        $this->save($state);
    }

    /**
     * Make an account the default for new photo or video generations.
     */
    public function makeDefault(string $id, string $kind): void
    {
        $state = $this->load();
        abort_unless(in_array($id, $this->ids(), true) && in_array($kind, ['photo', 'video'], true), 404);
        $state['active_'.$kind] = $id;
        $this->save($state);
    }

    /**
     * Name, plan and credits of an account, cached for a minute. When PixVerse cannot be asked, an error explains why;
     * errors are not cached, so the next refresh tries again.
     *
     * @return array{username: string, plan: string, credits: int}|array{error: string}|null
     */
    public function info(string $id, bool $fresh = false): ?array
    {
        $token = $this->token($id);
        if (! $token) {
            return null;
        }
        $key = 'pixverse-account-'.$id;
        if ($fresh) {
            Cache::forget($key);
        }
        $cached = Cache::get($key);
        if (isset($cached['username'])) {
            return $cached;
        }
        $info = $this->fetchInfo($token) ?? ['error' => self::TOKEN_REJECTED];
        if (isset($info['username'])) {
            Cache::put($key, $info, now()->addMinute());
        }

        return $info;
    }

    public const TOKEN_REJECTED = 'PixVerse бұл токенді қабылдамады: токен жарамсыз немесе мерзімі өткен.';

    /**
     * Tell a rejected token apart from PixVerse simply being unreachable.
     */
    public static function failureReason(string $output): string
    {
        $output = strtolower($output);

        return match (true) {
            str_contains($output, 'network error'), str_contains($output, 'econn'), str_contains($output, 'etimedout'), str_contains($output, 'enotfound'), str_contains($output, 'fetch failed') => 'PixVerse-ке қосылу мүмкін болмады (желі қатесі). Токен дұрыс болуы мүмкін — «↻ Жаңарту» басып, қайталап көріңіз.',
            str_contains($output, 'temporary file'), str_contains($output, 'permission denied') => 'Сервер PixVerse CLI-ды іске қоса алмады (уақытша папкаға рұқсат жоқ). Сайтты .\\dev.cmd немесе artisan serve арқылы қайта іске қосыңыз.',
            str_contains($output, 'not recognized'), str_contains($output, 'cannot find module'), str_contains($output, 'enoent') => 'Серверде PixVerse CLI немесе Node.js табылмады.',
            default => self::TOKEN_REJECTED,
        };
    }

    /**
     * @return array{username: string, plan: string, credits: int}|array{error: string}|null
     */
    protected function fetchInfo(string $token): ?array
    {
        try {
            $process = StudioPhoto::pixverse(['account', 'info', '--json'], $token);
        } catch (RuntimeException $error) {
            return ['error' => $error->getMessage()];
        }
        $process->setTimeout(60)->run();
        $data = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ! isset($data['username'])) {
            $output = $process->getErrorOutput().$process->getOutput();
            Log::warning('PixVerse account info failed', ['exit' => $process->getExitCode(), 'output' => mb_substr($output, 0, 1000)]);

            return ['error' => self::failureReason($output)];
        }

        return [
            'username' => (string) $data['username'],
            'plan' => (string) ($data['memberLabel'] ?? ''),
            'credits' => (int) ($data['credits']['total'] ?? 0),
            'slots' => $this->fetchSlots($token),
        ];
    }

    /**
     * Concurrent generation slots: how many images and videos the account is making right now, and its limit.
     *
     * @return array{image: array{used: int, limit: int}, video: array{used: int, limit: int}, shared: bool}|null
     */
    protected function fetchSlots(string $token): ?array
    {
        $process = StudioPhoto::pixverse(['account', 'slots', '--json'], $token);
        $process->setTimeout(60)->run();
        $data = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ! isset($data['image'], $data['video'])) {
            return null;
        }

        return [
            'image' => ['used' => (int) ($data['image']['used'] ?? 0), 'limit' => (int) ($data['image']['limit'] ?? 0)],
            'video' => ['used' => (int) ($data['video']['used'] ?? 0), 'limit' => (int) ($data['video']['limit'] ?? 0)],
            'shared' => (bool) ($data['shared_pool'] ?? false),
        ];
    }
}
