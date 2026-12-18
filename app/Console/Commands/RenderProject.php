<?php

namespace App\Console\Commands;

use App\Services\CapcutFilm;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RenderProject extends Command
{
    protected $signature = 'studio:render {project} {--limit= : Only the first N clips, for a quick preview}';

    protected $description = 'Assemble the project videos into one film in CapCut and keep it in the CapCut cloud';

    public function handle(CapcutFilm $film): int
    {
        $id = (int) $this->argument('project');
        $items = DB::table('materials')->where('project_id', $id)->where(fn ($query) => $query->whereNotNull('clip')->orWhere('mime', 'like', 'video/%'))
            ->orderBy('id')->get()->sort(function ($left, $right) {
                $sections = ['people' => 0, 'school' => 1, 'gallery' => 2, 'vignette' => 3];
                $section = $sections[$left->category] <=> $sections[$right->category];
                $leftImported = str_contains($left->file, '/imported/');
                $rightImported = str_contains($right->file, '/imported/');

                return $section ?: ($rightImported <=> $leftImported)
                    ?: ($leftImported && $rightImported ? strnatcasecmp(basename($left->file), basename($right->file)) : 0)
                    ?: ($left->id <=> $right->id);
            })->values();
        if ($items->isEmpty()) {
            $this->error('No project materials.');

            return self::FAILURE;
        }
        if ($limit = (int) $this->option('limit')) {
            $items = $items->take($limit)->values();
        }
        $state = $film->render($id, $items, fn (string $line) => $this->line($line));
        $this->info('CapCut: '.($state['editor_url'] ?? 'дайын'));

        return self::SUCCESS;
    }
}
