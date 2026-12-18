<?php

namespace App\Services;

use App\Exceptions\CapcutBusyException;
use Closure;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Builds a project's film in CapCut in the style of the "Ақөзен мектебі 20 жылдық" template and keeps it in the
 * connected account's CapCut cloud: the clips and template pictures are imported into the cloud space, the film is
 * saved as an editable CapCut Web project, rendered by CapCut's own renderer, and the finished MP4 is imported into
 * the cloud space too. The site keeps only the CapCut identifiers.
 */
class CapcutFilm
{
    /** Template layout, measured on the original CapCut project (positions are normalised, y up). */
    private const INTRO_MS = 6100;

    private const OUTRO_MS = 8800;

    private const LONGEST_CLIP_MS = 8000;

    /** CapCut's gateway gives up after about a minute, so clips are imported a few at a time. */
    private const IMPORT_BATCH = 4;

    private const IMPORT_ATTEMPTS = 3;

    private const TRANSITION = 'vimo://6724845717472416269';

    private const TRANSITION_MS = 466;

    private const STARS = 'vimo://7395465237794770182';

    private const FONT = 'vimo://7533523458274151681';

    private const GLOW = 'vimo://7488473696475106621';

    private const WORD_ART = 'vimo://7336825646674349317';

    /** @var array<string, array{file: string, mime: string}> */
    private const ASSETS = [
        'canvas' => ['file' => 'film/capcut/canvas.png', 'mime' => 'image/png'],
        'fade' => ['file' => 'film/capcut/fade.png', 'mime' => 'image/png'],
        'intro' => ['file' => 'film/capcut/intro.png', 'mime' => 'image/png'],
        'twenty' => ['file' => 'film/capcut/twenty.png', 'mime' => 'image/png'],
        'music' => ['file' => 'film/music.mp3', 'mime' => 'audio/mpeg'],
    ];

    public function __construct(private CapcutMcp $mcp, private StudioMedia $media) {}

    /**
     * Make (or update) the project's CapCut film and render it.
     *
     * @param  Collection<int, object>  $items  clips in film order
     * @param  (Closure(string): void)|null  $log
     * @return array<string, mixed> the stored film state
     */
    public function render(int $projectId, Collection $items, ?Closure $log = null): array
    {
        $log ??= fn (string $line) => null;
        $project = DB::table('projects')->where('id', $projectId)->first(['name', 'generation_settings']);
        $settings = json_decode((string) $project->generation_settings, true) ?: [];
        $film = FilmTemplate::resolve($project->name, (array) ($settings['film'] ?? []));

        $log('CapCut: шаблон файлдары');
        $assets = $this->assets();
        $log('CapCut: видеолар бұлтқа жүктелуде ('.$items->count().')');
        $clips = $this->import($items->map(fn ($item) => [
            'key' => 'material-'.$item->id.'-'.md5((string) ($item->clip ?? $item->file)),
            'path' => $item->clip ?? $item->file,
            'name' => 'material-'.$item->id.'.mp4',
            'mime' => 'video/mp4',
        ])->values()->all());
        $durations = $this->durations(array_values($clips));
        $photo = $this->groupPhoto($projectId);
        $outro = $photo ? $this->import([$photo])[$photo['key']] : null;

        $draft = $this->draft($film, $items, $clips, $durations, $assets, $outro);
        $json = json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $state = $this->state($projectId);

        $log('CapCut: жоба бұлтқа сақталуда');
        $saved = $this->save($json, $state);
        $log('CapCut: видео экспортталуда');
        $rendered = $this->renderDraft($json, $projectId);
        $log('CapCut: дайын фильм бұлтқа сақталуда');
        $import = $this->mcp->call('capcut_attachment_upload', ['files' => [[
            'download_url' => $rendered['download_url'],
            'file_id' => 'tulekter-film-'.$projectId.'-'.time(),
            'file_name' => mb_substr($project->name, 0, 200).'.mp4',
            'mime_type' => 'video/mp4',
        ]]], 900)['results'][0] ?? [];

        $state = [
            'session_id' => $saved['session_id'] ?? $state['session_id'] ?? null,
            'package_id' => $saved['server_package_id'] ?? null,
            'editor_url' => $saved['web_editor_url'] ?? $state['editor_url'] ?? null,
            'vid' => $import['vid'] ?? $rendered['vid'],
            'render_vid' => $rendered['vid'],
            'asset_id' => $import['asset_id'] ?? null,
            'workspace_id' => $import['workspace_id'] ?? null,
            'duration_ms' => $draft['segments'][1]['timeline']['duration.ms'],
            'rendered_at' => now()->toIso8601String(),
        ];
        $this->writeState($projectId, $state);

        return $state;
    }

    /**
     * Forget a deleted project's film record (the film itself stays in the CapCut cloud).
     */
    public function forget(int $projectId): void
    {
        File::delete($this->statePath($projectId));
    }

    /**
     * A failure in words an admin can act on.
     */
    public static function explain(?\Throwable $exception): string
    {
        $message = $exception?->getMessage() ?? '';

        return match (true) {
            $exception instanceof TimeoutExceededException, $exception instanceof MaxAttemptsExceededException => 'Монтаж тым ұзаққа созылды, қайталап көріңіз.',
            default => 'Монтаж қатесі: '.mb_substr($message, 0, 400),
        };
    }

    /**
     * Remember why the last assembly failed, to show it on the project page (the earlier film stays as it was).
     */
    public function rememberError(int $projectId, ?string $message): void
    {
        $state = $this->state($projectId);
        $state['error'] = $message === null ? null : mb_substr($message, 0, 500);
        $this->writeState($projectId, array_filter($state, fn ($value) => $value !== null));
    }

    /**
     * The film's current playable address and cover, looked up from CapCut (its links expire, the VID does not).
     *
     * @return array{url: string, original: string, cover: ?string}|null
     */
    public function playback(int $projectId): ?array
    {
        $vid = $this->state($projectId)['vid'] ?? null;
        if (! $vid) {
            return null;
        }
        $media = $this->mcp->call('capcut_batch_media_url', ['vids' => [$vid]], 60)['media'][0] ?? [];
        $url = $media['url'] ?? $media['original_url'] ?? '';

        return $url === '' ? null : ['url' => $url, 'original' => $media['original_url'] ?? $url, 'cover' => $media['cover_url'] ?? null];
    }

    /**
     * @return array<string, mixed>
     */
    public function state(int $projectId): array
    {
        $path = $this->statePath($projectId);

        return is_file($path) ? (json_decode(File::get($path), true) ?: []) : [];
    }

    /**
     * @param  array{title: string, years: string, number: string, outro: string}  $film
     * @param  Collection<int, object>  $items
     * @param  array<string, string>  $clips  key => vid://
     * @param  array<string, int>  $durations  vid:// => ms
     * @param  array<string, string>  $assets
     * @return array{version: string, segments: list<array<string, mixed>>}
     */
    public function draft(array $film, Collection $items, array $clips, array $durations, array $assets, ?string $outroPhoto): array
    {
        $segments = [['id' => 'draft', 'type' => 'DRAFT', 'attributes' => ['width' => 1080, 'height' => 1920, 'ratio_type' => '9:16']]];
        $main = [$this->picture('intro', $assets['intro'], 0, self::INTRO_MS, 1, 1080, 1920)];
        if ($film['number'] === '20') {
            $segments[] = $this->picture('twenty', $assets['twenty'], 0, self::INTRO_MS, 3, 1285, 832, ['position_y' => 0.4537, 'scale_x' => 0.8148, 'scale_y' => 0.8148]);
        } elseif ($film['number'] !== '') {
            $segments[] = $this->text('number', $film['number'], 0, self::INTRO_MS, 0.42, 5.2, 3, ['text_color' => '#D4A23A', 'font_color' => '#D4A23A', 'border_color' => '#F8E08E', 'border_width' => 0.05], false);
        }
        $segments[] = $this->text('intro-title', $film['title'], 0, self::INTRO_MS, -0.2408, 1.1085, 4, ['line_spacing' => 0.3]);
        if ($film['number'] !== '') {
            $segments[] = $this->text('intro-word', 'Жылдық', 0, self::INTRO_MS, 0.1233, 1.2438, 5, ['flower' => self::WORD_ART, 'text_color' => '#3F3F3F', 'font_color' => '#3F3F3F']);
        }

        $cursor = self::INTRO_MS;
        foreach ($items->values() as $index => $item) {
            $source = $clips['material-'.$item->id.'-'.md5((string) ($item->clip ?? $item->file))];
            $length = min(self::LONGEST_CLIP_MS, $durations[$source] ?? 5000);
            $main[] = ['id' => 'clip-'.$index, 'type' => 'VIDEO', 'parent_id' => 'draft',
                'attributes' => ['source' => $source, 'meta_type' => 'video', 'start.ms' => 0, 'volume' => 0],
                'layout' => ['layer' => 1, 'position_y' => $item->category === 'people' ? 0.1355 : 0],
                'timeline' => ['start.ms' => $cursor, 'duration.ms' => $length]];
            if ($item->category === 'people') {
                $segments[] = $this->text('name-'.$index, implode("\n", FilmTemplate::nameLines($item->name)), $cursor, $length, -0.7379, 1.8416, 5, ['line_spacing' => 0.15]);
            }
            $cursor += $length;
        }
        $clipsStart = self::INTRO_MS;
        $clipsLength = $cursor - $clipsStart;
        if ($clipsLength > 0) {
            $segments[] = $this->picture('fade', $assets['fade'], $clipsStart, $clipsLength, 2, 1080, 1920);
            if ($film['years'] !== '') {
                $segments[] = $this->text('header', $film['years'], $clipsStart, $clipsLength, 0.9178, 2.3, 4, [], false);
            }
        }
        if ($outroPhoto) {
            $main[] = $this->picture('outro', $outroPhoto, $cursor, self::OUTRO_MS, 1, null, null, ['position_y' => 0.15]);
        }
        $segments[] = $this->text('outro-text', $film['outro'], $cursor, self::OUTRO_MS, -0.4479, 1.4745, 4);
        $total = $cursor + self::OUTRO_MS;

        foreach ($main as $position => $segment) {
            $next = $main[$position + 1] ?? null;
            if ($next && $next['timeline']['start.ms'] === $segment['timeline']['start.ms'] + $segment['timeline']['duration.ms']) {
                $segment['attributes']['transition'] = self::TRANSITION;
                $segment['attributes']['transition.duration.ms'] = self::TRANSITION_MS;
            }
            $segments[] = $segment;
        }
        array_splice($segments, 1, 0, [$this->picture('canvas', $assets['canvas'], 0, $total, 0, 1080, 1920)]);
        $segments[] = ['id' => 'music', 'type' => 'AUDIO', 'parent_id' => 'draft',
            'attributes' => ['source' => $assets['music'], 'meta_type' => 'MUSIC', 'start.ms' => 0, 'volume' => 1, 'fade_out.ms' => 2500, 'auto_loop' => $total > 255000],
            'layout' => ['layer' => 0], 'timeline' => ['start.ms' => 0, 'duration.ms' => $total]];
        $segments[] = ['id' => 'stars', 'type' => 'VIDEO_EFFECT', 'parent_id' => 'draft', 'attributes' => ['source' => self::STARS],
            'layout' => ['layer' => 7], 'timeline' => ['start.ms' => 0, 'duration.ms' => $total]];

        return ['version' => '0.1.0', 'segments' => $segments];
    }

    /**
     * Dark lettering with the template's white glow, fading in and out like the template's text animations.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function text(string $id, string $content, int $start, int $length, float $y, float $scale, int $layer, array $attributes = [], bool $fade = true): array
    {
        $layout = ['layer' => $layer, 'position_x' => 0, 'position_y' => $y, 'scale_x' => $scale, 'scale_y' => $scale];
        if ($fade && $length > 1500) {
            $layout['alpha.keyframes'] = [['time.ms' => 0, 'value' => 0], ['time.ms' => 500, 'value' => 1], ['time.ms' => $length - 400, 'value' => 1], ['time.ms' => $length, 'value' => 0]];
        }

        return ['id' => $id, 'type' => 'TEXT', 'parent_id' => 'draft',
            'attributes' => array_merge(['content' => $content, 'font' => self::FONT, 'font_size' => 15, 'alignment' => 1, 'flower' => self::GLOW, 'text_alpha' => 0.9], $attributes),
            'layout' => $layout, 'timeline' => ['start.ms' => $start, 'duration.ms' => $length]];
    }

    /**
     * @param  array<string, float>  $layout
     * @return array<string, mixed>
     */
    private function picture(string $id, string $source, int $start, int $length, int $layer, ?int $width, ?int $height, array $layout = []): array
    {
        return ['id' => $id, 'type' => 'VIDEO', 'parent_id' => 'draft',
            'attributes' => array_filter(['source' => $source, 'meta_type' => 'photo', 'width' => $width, 'height' => $height], fn ($value) => $value !== null),
            'layout' => ['layer' => $layer] + $layout, 'timeline' => ['start.ms' => $start, 'duration.ms' => $length]];
    }

    /**
     * Save the film as an editable CapCut Web project: update the project's earlier draft when there is one,
     * otherwise (or if CapCut refuses the update, e.g. after edits in the browser) start a new one.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function save(string $json, array $state): array
    {
        if (! empty($state['session_id']) && ! empty($state['package_id'])) {
            try {
                return $this->mcp->call('push_stdraft_snapshot', ['session_id' => $state['session_id'], 'base_package_id' => $state['package_id'], 'stdraft_json' => $json, 'include_stdraft' => false], 300);
            } catch (RuntimeException) {
                // fall through to a fresh draft
            }
        }

        return $this->mcp->call('push_stdraft_snapshot', ['base_package_id' => '', 'stdraft_json' => $json, 'include_stdraft' => false], 300);
    }

    /**
     * @return array{vid: string, download_url: string}
     */
    private function renderDraft(string $json, int $projectId): array
    {
        $task = $this->mcp->call('codeact_render_submit', ['request_id' => 'tulekter-'.$projectId.'-'.time(), 'stdraft_json' => $json], 300);
        $taskId = $task['task_id'] ?? throw new RuntimeException('CapCut экспортты қабылдамады: '.json_encode($task, JSON_UNESCAPED_UNICODE));
        $deadline = time() + 3600;
        do {
            $this->pause((int) ($task['poll_after_seconds'] ?? 5));
            $task = $this->mcp->call('codeact_render_query', ['task_id' => $taskId], 120);
        } while (in_array($task['status'] ?? '', ['submitted', 'queued', 'running', 'processing'], true) && time() < $deadline);
        if (($task['status'] ?? '') !== 'success' || empty($task['vid']) || empty($task['download_url'])) {
            throw new RuntimeException('CapCut экспорты аяқталмады: '.($task['error_message'] ?? $task['message'] ?? $task['status'] ?? 'белгісіз күй'));
        }

        return ['vid' => $task['vid'], 'download_url' => $task['download_url']];
    }

    protected function pause(int $seconds): void
    {
        if ($seconds > 0) {
            sleep(min(30, $seconds));
        }
    }

    /**
     * Template pictures and music, imported into the cloud once and reused.
     *
     * @return array<string, string>
     */
    private function assets(): array
    {
        $refs = $this->import(collect(self::ASSETS)->map(fn ($asset, $name) => [
            'key' => 'asset-'.$name.'-'.md5_file(resource_path($asset['file'])),
            'path' => resource_path($asset['file']),
            'name' => $name.'.'.pathinfo($asset['file'], PATHINFO_EXTENSION),
            'mime' => $asset['mime'],
        ])->values()->all());

        return collect(array_keys(self::ASSETS))->mapWithKeys(fn ($name) => [
            $name => $refs['asset-'.$name.'-'.md5_file(resource_path(self::ASSETS[$name]['file']))],
        ])->all();
    }

    /**
     * Import files into the CapCut cloud space by public link (local files are first given one through PixVerse),
     * remembering each reference so a file is imported once.
     *
     * @param  list<array{key: string, path: string, name: string, mime: string}>  $files
     * @return array<string, string> key => vid://… or tos://…
     */
    private function import(array $files): array
    {
        $known = $this->readRefs();
        $missing = array_values(array_filter($files, fn ($file) => ! isset($known[$file['key']])));
        foreach (array_chunk($missing, self::IMPORT_BATCH) as $batch) {
            $request = array_map(fn ($file) => [
                'download_url' => $this->publicUrl($file['path']),
                'file_id' => 'tulekter-'.$file['key'],
                'file_name' => $file['name'],
                'mime_type' => $file['mime'],
            ], $batch);
            $results = $this->upload($request);
            foreach ($batch as $index => $file) {
                $result = collect($results)->firstWhere('file_id', 'tulekter-'.$file['key']) ?? ($results[$index] ?? []);
                $ref = ! empty($result['vid']) ? 'vid://'.$result['vid'] : (! empty($result['uri']) ? 'tos://'.$result['uri'] : null);
                if (! $ref) {
                    throw new RuntimeException('CapCut «'.$file['name'].'» файлын қабылдамады: '.($result['error_message'] ?? $result['status'] ?? 'жауап жоқ'));
                }
                $known[$file['key']] = $ref;
            }
            $this->writeRefs($known);
        }

        return collect($files)->mapWithKeys(fn ($file) => [$file['key'] => $known[$file['key']]])->all();
    }

    /**
     * Import a batch, retrying when CapCut's gateway times out: a timed-out batch is sent again one file at a time,
     * so a few slow videos cannot fail the whole film.
     *
     * @param  list<array<string, string>>  $request
     * @return list<array<string, mixed>>
     */
    private function upload(array $request): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->mcp->call('capcut_attachment_upload', ['files' => $request], 900)['results'] ?? [];
            } catch (CapcutBusyException $exception) {
                if (count($request) > 1) {
                    return array_merge(...array_map(fn ($file) => $this->upload([$file]), $request));
                }
                if ($attempt >= self::IMPORT_ATTEMPTS) {
                    throw new RuntimeException('CapCut «'.$request[0]['file_name'].'» файлын '.self::IMPORT_ATTEMPTS.' рет қабылдай алмады: '.$exception->getMessage(), previous: $exception);
                }
                $this->pause(10 * $attempt);
            }
        }
    }

    private function publicUrl(string $path): string
    {
        if (StudioMedia::isRemote($path)) {
            return $path;
        }
        $local = is_file($path) ? $path : StudioMedia::locate($path);
        if (! is_file($local)) {
            throw new RuntimeException('Файл табылмады: '.basename($path));
        }

        return $this->media->upload($local)['url'];
    }

    /**
     * @param  list<string>  $refs
     * @return array<string, int> vid:// => milliseconds
     */
    private function durations(array $refs): array
    {
        $vids = array_values(array_unique(array_map(fn ($ref) => substr($ref, 6), array_filter($refs, fn ($ref) => str_starts_with($ref, 'vid://')))));
        $durations = [];
        foreach (array_chunk($vids, 20) as $batch) {
            foreach ($this->mcp->call('capcut_batch_media_url', ['media_format' => 'metadata', 'vids' => $batch], 120)['media'] ?? [] as $media) {
                if (! empty($media['vid']) && ($media['duration'] ?? 0) > 0) {
                    $durations['vid://'.$media['vid']] = (int) round($media['duration'] * 1000);
                }
            }
        }

        return $durations;
    }

    /**
     * The closing picture: the first school or gallery photo, improved when possible.
     *
     * @return array{key: string, path: string, name: string, mime: string}|null
     */
    private function groupPhoto(int $projectId): ?array
    {
        $photo = DB::table('materials')->where('project_id', $projectId)->whereIn('category', ['school', 'gallery'])
            ->where(fn ($query) => $query->whereNull('mime')->orWhere('mime', 'like', 'image/%'))
            ->orderByRaw("category = 'school' desc")->orderBy('id')->get(['id', 'file', 'enhanced_file'])
            ->first(fn ($photo) => StudioMedia::exists($photo->enhanced_file ?? $photo->file));
        if (! $photo) {
            return null;
        }
        $path = $photo->enhanced_file ?? $photo->file;
        $extension = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION)) ?: 'jpg';

        return ['key' => 'photo-'.$photo->id.'-'.md5($path), 'path' => $path, 'name' => 'group.'.$extension, 'mime' => $extension === 'png' ? 'image/png' : 'image/jpeg'];
    }

    /**
     * @return array<string, string>
     */
    private function readRefs(): array
    {
        $path = storage_path('app/private/capcut/media.json');
        if (! is_file($path)) {
            return [];
        }

        return rescue(fn () => json_decode(Crypt::decryptString(File::get($path)), true), [], false) ?: [];
    }

    /**
     * @param  array<string, string>  $refs
     */
    private function writeRefs(array $refs): void
    {
        File::ensureDirectoryExists(storage_path('app/private/capcut'));
        File::put(storage_path('app/private/capcut/media.json'), Crypt::encryptString(json_encode($refs, JSON_THROW_ON_ERROR)));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function writeState(int $projectId, array $state): void
    {
        File::ensureDirectoryExists(dirname($this->statePath($projectId)));
        File::put($this->statePath($projectId), json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    private function statePath(int $projectId): string
    {
        return storage_path("app/private/capcut/projects/$projectId.json");
    }
}
