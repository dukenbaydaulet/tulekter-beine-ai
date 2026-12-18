<?php

namespace App\Console\Commands;

use App\Services\StudioPhoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class ServerCheck extends Command
{
    protected $signature = 'studio:server-check';

    protected $description = 'Check that this PHP can run the PixVerse CLI (proc_open, Node.js, pixverse) and save the result for the accounts page';

    public function handle(): int
    {
        $result = [
            'checked_at' => now()->toIso8601String(),
            'php' => PHP_VERSION.' ('.PHP_SAPI.', '.PHP_BINARY.')',
            'proc_open' => StudioPhoto::canRunProcesses(),
            'node' => null,
            'pixverse' => null,
        ];
        if ($result['proc_open']) {
            $result['node'] = $this->version(['node', '-v']);
            $cli = PHP_OS_FAMILY === 'Windows' ? ['node', config('studio.pixverse_entry'), '--version'] : ['pixverse', '--version'];
            $result['pixverse'] = $this->version($cli);
            $result['pixverse_path'] = PHP_OS_FAMILY === 'Windows' ? null : (new ExecutableFinder)->find('pixverse');
        }
        File::ensureDirectoryExists(storage_path('app/private'));
        File::put(self::path(), json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        foreach ($result as $name => $value) {
            $this->line($name.': '.(is_bool($value) ? ($value ? 'бар' : 'ЖОҚ') : ($value ?? 'ЖОҚ')));
        }

        return $result['proc_open'] && $result['node'] && $result['pixverse'] ? self::SUCCESS : self::FAILURE;
    }

    public static function path(): string
    {
        return storage_path('app/private/server-check.json');
    }

    /**
     * @param  list<string>  $command
     */
    private function version(array $command): ?string
    {
        try {
            $process = new Process($command, null, StudioPhoto::cliEnvironment());
            $process->setTimeout(30)->run();

            return $process->isSuccessful() ? trim($process->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
