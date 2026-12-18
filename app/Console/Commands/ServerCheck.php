<?php

namespace App\Console\Commands;

use App\Services\StudioPhoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ServerCheck extends Command
{
    protected $signature = 'studio:server-check';

    protected $description = 'Check that this server can reach PixVerse and process photos, and save the result for the accounts page';

    public function handle(): int
    {
        $result = [
            'checked_at' => now()->toIso8601String(),
            'php' => PHP_VERSION.' ('.PHP_SAPI.', '.PHP_BINARY.')',
            'gd' => extension_loaded('gd'),
            'pixverse' => null,
        ];
        try {
            $process = StudioPhoto::pixverse(['account', 'info', '--json']);
            $process->run();
            $info = json_decode($process->getOutput(), true);
            $result['pixverse'] = $process->isSuccessful() ? ($info['username'] ?? '?').' · '.($info['credits']['total'] ?? 0).' кредит' : null;
            $result['pixverse_error'] = $process->isSuccessful() ? null : $process->message();
        } catch (Throwable $error) {
            $result['pixverse_error'] = $error->getMessage();
        }
        File::ensureDirectoryExists(storage_path('app/private'));
        File::put(self::path(), json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        foreach ($result as $name => $value) {
            $this->line($name.': '.(is_bool($value) ? ($value ? 'бар' : 'ЖОҚ') : ($value ?? '—')));
        }

        return $result['gd'] && $result['pixverse'] ? self::SUCCESS : self::FAILURE;
    }

    public static function path(): string
    {
        return storage_path('app/private/server-check.json');
    }
}
