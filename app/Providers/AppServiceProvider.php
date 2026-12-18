<?php

namespace App\Providers;

use App\Services\QueueAutostart;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /*
         * `artisan serve` passes only a few environment variables to the PHP server. Without TEMP/TMP,
         * PHP on Windows falls back to C:\Windows for temporary files, and every PixVerse CLI call
         * (Symfony Process) fails there with "Permission denied".
         */
        ServeCommand::$passthroughVariables = array_values(array_unique([...ServeCommand::$passthroughVariables, 'TEMP', 'TMP']));

        /*
         * A queued job starts a background worker (see QueueAutostart). Jobs are often queued inside a
         * transaction, so wait for the commit: a worker started earlier would find the queue empty and exit.
         */
        Event::listen(JobQueued::class, fn () => DB::afterCommit(fn () => QueueAutostart::kick()));
        // A worker taking a job looks at the backlog again and brings in more workers while slots are free.
        Event::listen(JobProcessing::class, fn () => QueueAutostart::kick());
    }
}
