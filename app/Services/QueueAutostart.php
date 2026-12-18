<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Starts queue workers in the background when jobs are queued, so running `php artisan serve`
 * alone is enough: photo, video and film jobs no longer wait for a manually started worker.
 *
 * Workers use `--stop-when-empty` and exit once the queue is drained. Up to `queue.autostart_workers` run side by
 * side so the PixVerse account's concurrent slots are used at once; a worker that picks up a job checks again, so a
 * backlog that grows later still gets more workers. Extra workers are harmless because each job is reserved once.
 * Set QUEUE_AUTOSTART=false where a supervisor keeps workers running.
 */
class QueueAutostart
{
    public static function kick(): void
    {
        if (! config('queue.autostart') || app()->runningUnitTests() || config('queue.default') === 'sync') {
            return;
        }
        // Freshly started workers need a moment to reserve their jobs, so do not count again straight away.
        if (! Cache::add('queue-autostart', now()->timestamp, 5)) {
            return;
        }
        for ($started = 0, $wanted = self::workersToStart(); $started < $wanted; $started++) {
            self::spawn();
        }
    }

    /**
     * Workers still missing: one per waiting job, up to the limit, counting each job being worked on as a busy worker.
     */
    public static function workersToStart(): int
    {
        $limit = max(1, (int) config('queue.autostart_workers', 8));
        $connection = config('queue.default');
        if (config("queue.connections.$connection.driver") !== 'database') {
            return 1;
        }
        $jobs = DB::connection(config("queue.connections.$connection.connection"))->table(config("queue.connections.$connection.table", 'jobs'));
        $busy = (clone $jobs)->whereNotNull('reserved_at')->where('reserved_at', '>', now()->subSeconds((int) config("queue.connections.$connection.retry_after", 90))->getTimestamp())->count();
        $waiting = (clone $jobs)->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->count();

        return max(0, min($limit - $busy, $waiting));
    }

    private static function spawn(): void
    {
        $php = self::phpBinary();
        $artisan = base_path('artisan');
        $arguments = 'queue:work --stop-when-empty --tries=1 --timeout=21600 --sleep=1';

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                pclose(popen('start "" /B '.escapeshellarg($php).' '.escapeshellarg($artisan).' '.$arguments.' > NUL 2>&1', 'r'));
            } else {
                exec(escapeshellarg($php).' '.escapeshellarg($artisan).' '.$arguments.' > /dev/null 2>&1 &');
            }
        } catch (Throwable $error) {
            Log::warning('Queue worker could not be started', ['error' => $error->getMessage()]);
        }
    }

    /**
     * Under php-fpm or php-cgi PHP_BINARY is not the CLI, so look for php(.exe) next to it.
     */
    private static function phpBinary(): string
    {
        $configured = (string) config('queue.autostart_php', '');
        if ($configured !== '') {
            return $configured;
        }
        $binary = PHP_BINARY;
        $name = strtolower(basename($binary));
        if (str_contains($name, 'php-fpm') || str_contains($name, 'php-cgi')) {
            $cli = dirname($binary).DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
            if (is_file($cli)) {
                return $cli;
            }
        }

        return $binary ?: 'php';
    }
}
