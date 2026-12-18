<?php

namespace App\Jobs;

use App\Services\CapcutFilm;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

class RenderProjectVideo implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 21600;

    public function __construct(public int $projectId) {}

    public function uniqueId(): string
    {
        return (string) $this->projectId;
    }

    public function handle(): void
    {
        $project = DB::table('projects')->where('id', $this->projectId);
        if (! (clone $project)->exists()) {
            return;
        }
        $project->update(['render_status' => 'running']);
        app(CapcutFilm::class)->rememberError($this->projectId, null);
        if (Artisan::call('studio:render', ['project' => $this->projectId]) !== 0) {
            throw new \RuntimeException(trim(Artisan::output()) ?: 'Render failed');
        }
        $project->update(['render_status' => 'ready']);
    }

    public function failed(?Throwable $exception): void
    {
        DB::table('projects')->where('id', $this->projectId)->update(['render_status' => 'failed']);
        app(CapcutFilm::class)->rememberError($this->projectId, CapcutFilm::explain($exception));
    }
}
