<?php

namespace App\Http\Controllers;

use App\Jobs\EnhanceMaterial;
use App\Jobs\RenderProjectVideo;
use App\Models\User;
use App\Services\CapcutFilm;
use App\Services\FilmTemplate;
use App\Services\GenerationSettings;
use App\Services\OpenAiUsage;
use App\Services\PixverseAccounts;
use App\Services\PixverseCatalog;
use App\Services\PixverseCredits;
use App\Services\StudioMedia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StudioController extends Controller
{
    private function projects(Request $request)
    {
        $query = DB::table('projects');
        if ($request->user()->role !== 'admin') {
            $query->whereIn('id', DB::table('project_user')->select('project_id')->where('user_id', $request->user()->id));
        }

        return $query;
    }

    /**
     * A database-queue job waiting unclaimed for over a minute means no worker is running.
     */
    /**
     * What the film panel shows about the project's CapCut film.
     *
     * @return array{in_capcut: bool, editor_url: ?string, rendered_at: ?string, duration_ms: ?int, error: ?string}
     */
    private function filmSummary(int $id, bool $isAdmin): array
    {
        $state = app(CapcutFilm::class)->state($id);

        return [
            'in_capcut' => ! empty($state['vid']),
            'editor_url' => $isAdmin ? ($state['editor_url'] ?? null) : null,
            'rendered_at' => $state['rendered_at'] ?? null,
            'duration_ms' => $state['duration_ms'] ?? null,
            'error' => $isAdmin ? ($state['error'] ?? null) : null,
        ];
    }

    private function queueStalled(): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }

        return DB::table(config('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')
            ->where('available_at', '<', now()->subMinute()->getTimestamp())
            ->exists();
    }

    public function index(Request $request)
    {
        return Inertia::render('Projects', [
            'admin' => $request->user()->role === 'admin',
            'projects' => $this->projects($request)->latest('id')->get(['id', 'name', 'created_at']),
        ]);
    }

    public function create(Request $request)
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['name' => 'required|string|max:180']);
        $id = DB::table('projects')->insertGetId($data + ['invite' => Str::random(48), 'created_at' => now(), 'updated_at' => now()]);

        return redirect('/projects/'.$id);
    }

    public function show(Request $request, int $id)
    {
        $project = $this->projects($request)->where('id', $id)->firstOrFail();
        $isAdmin = $request->user()->role === 'admin';
        $creditLogs = $isAdmin ? DB::table('materials')->where('project_id', $id)->whereNotNull('credit_log')->pluck('credit_log', 'id')->map(PixverseCredits::summary(...))->filter() : collect();
        $openAi = $isAdmin ? DB::table('materials')->where('project_id', $id)->whereNotNull('openai_usage')->pluck('openai_usage', 'id')->map(OpenAiUsage::decode(...)) : collect();

        return Inertia::render('Project', [
            'credits' => $isAdmin ? [
                'image' => (int) $creditLogs->sum('image'),
                'video' => (int) $creditLogs->sum('video'),
                'generations' => (int) $creditLogs->sum('generations'),
                'pending' => (int) $creditLogs->sum('pending'),
            ] : null,
            'openAiUsage' => $isAdmin ? [
                'calls' => (int) $openAi->sum('calls'),
                'tokens' => (int) $openAi->sum(fn ($usage) => $usage['input_tokens'] + $usage['output_tokens']),
                'input_tokens' => (int) $openAi->sum('input_tokens'),
                'output_tokens' => (int) $openAi->sum('output_tokens'),
                'cost_usd' => round($openAi->sum('cost_usd'), 4),
                'unpriced' => $openAi->contains('unpriced', true),
            ] : null,
            'project' => ['id' => $id, 'name' => $project->name, 'render_status' => $project->render_status],
            'film' => $this->filmSummary($id, $isAdmin),
            'invite' => $request->user()->role === 'admin' ? route('invite', $project->invite) : null,
            'openAiConfigured' => $request->user()->role === 'admin' && filled(config('studio.openai_key')),
            'queueStalled' => $request->user()->role === 'admin' && $this->queueStalled(),
            'settings' => $request->user()->role === 'admin' ? GenerationSettings::forProject($id) : null,
            'filmDefaults' => $request->user()->role === 'admin' ? FilmTemplate::resolve($project->name, []) : null,
            'catalog' => $request->user()->role === 'admin' ? Inertia::defer(fn () => app(PixverseCatalog::class)->all()) : null,
            'accounts' => $request->user()->role === 'admin' ? Inertia::defer(fn () => app(PixverseAccounts::class)->options(), 'accounts') : null,
            'materials' => DB::table('materials')->where('project_id', $id)->orderBy('id')->get(['file', 'id', 'category', 'name', 'status', 'mime', 'photo_state', 'pending_slots', 'slot_status', 'review_note', 'photo_variants', 'clip', 'second', 'enhanced_file', 'enhanced_second'])->map(function ($material) use ($isAdmin, $creditLogs, $openAi) {
                if ($isAdmin) {
                    $material->credits = $creditLogs[$material->id] ?? null;
                    $material->openai = isset($openAi[$material->id]) ? [
                        'calls' => $openAi[$material->id]['calls'],
                        'tokens' => $openAi[$material->id]['input_tokens'] + $openAi[$material->id]['output_tokens'],
                        'input_tokens' => $openAi[$material->id]['input_tokens'],
                        'output_tokens' => $openAi[$material->id]['output_tokens'],
                        'cost_usd' => round($openAi[$material->id]['cost_usd'], 4),
                        'unpriced' => $openAi[$material->id]['unpriced'],
                    ] : null;
                }
                $material->source_filename = str_contains($material->file, '/imported/') ? basename($material->file) : null;
                unset($material->file);
                foreach (['second', 'enhanced_file', 'enhanced_second', 'clip'] as $slot) {
                    $material->{$slot} = filled($material->{$slot});
                }
                $material->pending_slots = json_decode($material->pending_slots ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $material->slot_status = collect(json_decode($material->slot_status ?? '[]', true) ?: [])->map(fn ($slot) => $slot['state'] ?? null);
                $material->photo_variants = array_map('basename', json_decode($material->photo_variants ?? '[]', true, flags: JSON_THROW_ON_ERROR));

                return $material;
            }),
        ]);
    }

    public function upload(Request $request, int $id, StudioMedia $media)
    {
        $this->projects($request)->where('id', $id)->firstOrFail();
        $person = $request->category === 'people';
        $image = 'image|mimes:jpg,jpeg,png,webp|max:20480';
        $rule = $request->user()->role !== 'admin' || $person || $request->category === 'vignette' ? $image : 'file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:102400';
        $data = $request->validate([
            'category' => 'required|in:people,school,gallery,vignette',
            'name' => ($person ? 'required' : 'nullable').'|string|max:180',
            'status' => 'nullable|string|max:2000',
            'file' => 'required|'.$rule,
            'second' => $person ? 'required|'.$image : 'prohibited',
        ]);
        $paths = [];
        $uploadToken = app(PixverseAccounts::class)->resolve(GenerationSettings::forProject($id)['photo']['account'])['token'];
        try {
            foreach (['file', 'second'] as $slot) {
                if ($request->hasFile($slot)) {
                    $upload = $request->file($slot);
                    if (in_array(strtolower($upload->getClientOriginalExtension()), StudioMedia::HOSTABLE, true)) {
                        try {
                            $paths[$slot] = $media->upload($upload->getRealPath(), $upload->getClientOriginalExtension(), $uploadToken)['url'];
                        } catch (RuntimeException $error) {
                            report($error);
                            throw ValidationException::withMessages([$slot => 'Файлды PixVerse-ке жүктеу мүмкін болмады. PixVerse токенін тексеріп, қайталап көріңіз.']);
                        }

                        continue;
                    }
                    $path = $upload->store("projects/$id", 'local');
                    if (! $path) {
                        throw new RuntimeException('Файлды сақтау мүмкін болмады.');
                    }
                    $paths[$slot] = $path;
                }
            }
            DB::table('materials')->insert($paths + [
                'project_id' => $id, 'category' => $data['category'], 'name' => $data['name'] ?? Str::limit($request->file('file')->getClientOriginalName(), 160),
                'status' => $data['status'] ?? null, 'mime' => $request->file('file')->getMimeType(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $error) {
            Storage::disk('local')->delete(array_values(array_filter($paths, fn ($path) => ! StudioMedia::isRemote($path))));
            throw $error;
        }

        return redirect('/projects/'.$id);
    }

    public function addClient(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        DB::table('projects')->where('id', $id)->firstOrFail();
        $request->merge(['phone' => preg_replace('/[+()\s-]/', '', (string) $request->input('phone'))]);
        $data = $request->validate(['phone' => 'required|regex:/^7[0-9]{10}$/', 'name' => 'required|string|max:150', 'password' => 'nullable|string|min:4|max:72']);
        DB::transaction(function () use ($id, $data) {
            $user = User::where('phone', $data['phone'])->first();
            if (! $user) {
                if (empty($data['password'])) {
                    throw ValidationException::withMessages(['password' => 'Жаңа клиентке пароль енгізіңіз.']);
                }
                $user = new User;
                $user->name = $data['name'];
                $user->phone = $data['phone'];
                $user->password = $data['password'];
                $user->save();
            }
            DB::table('project_user')->insertOrIgnore(['project_id' => $id, 'user_id' => $user->id]);
        });

        return back();
    }

    public function syncCredits(Request $request, int $id, PixverseCredits $credits): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $this->projects($request)->where('id', $id)->firstOrFail();
        try {
            $credits->sync();
        } catch (\Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['credits' => 'PixVerse-тен кредит мәліметін алу мүмкін болмады. Токенді тексеріңіз.']);
        }

        return back();
    }

    public function settings(Request $request, int $id, PixverseCatalog $catalog): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $this->projects($request)->where('id', $id)->firstOrFail();
        $settings = array_replace_recursive(GenerationSettings::defaults(), $request->validate(GenerationSettings::rules()));
        $settings['photo']['prompt'] = (string) $settings['photo']['prompt'];
        $settings['video']['prompt'] = (string) $settings['video']['prompt'];
        $settings['film'] = array_map(fn ($value) => trim(str_replace("\r", '', (string) $value)), $settings['film']);
        GenerationSettings::ensureSupported($settings, $catalog->all(), app(PixverseAccounts::class)->ids());
        DB::table('projects')->where('id', $id)->update(['generation_settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        return back()->with('status', 'settings-saved');
    }

    public function enhance(Request $request, int $id, int $item): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['action' => 'sometimes|in:photo,video', 'slot' => 'sometimes|prohibited_if:action,video|in:file,second']);

        return $this->queueMaterials($id, $data['action'] ?? 'photo', $item, $data['slot'] ?? null);
    }

    public function batch(Request $request, int $id, string $category): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['action' => 'required|in:photo,video']);

        return $this->queueMaterials($id, $data['action'], category: $category);
    }

    private function queueMaterials(int $id, string $action, ?int $item = null, ?string $slot = null, ?string $category = null): RedirectResponse
    {
        DB::transaction(function () use ($id, $action, $item, $slot, $category) {
            $project = DB::table('projects')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (in_array($project->render_status, ['queued', 'running'], true)) {
                throw ValidationException::withMessages(['enhance' => 'Фильм монтажының аяқталуын күтіңіз.']);
            }
            $query = DB::table('materials')->where('project_id', $id)->lockForUpdate()->orderBy('id');
            $items = $item !== null ? [$query->where('id', $item)->firstOrFail()] : $query->where('category', $category)->where('mime', 'like', 'image/%')->get();
            foreach ($items as $material) {
                abort_unless(str_starts_with($material->mime, 'image/'), 422);
                $makeClip = $action !== 'photo';
                $pending = json_decode($material->pending_slots ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $busy = in_array($material->photo_state, ['queued', 'processing', 'animating'], true);
                if ($busy && ($makeClip || ! $pending)) {
                    continue;
                }
                abort_if($makeClip && $material->category === 'vignette', 422);
                $slots = $material->second ? ['file', 'second'] : ['file'];
                if ($slot !== null) {
                    abort_unless(in_array($slot, $slots, true), 422);
                    $slots = [$slot];
                }
                if ($action === 'video') {
                    if (! $material->enhanced_file || (($material->category === 'people' || $material->second) && ! $material->enhanced_second)) {
                        if ($item !== null) {
                            throw ValidationException::withMessages(['enhance' => 'Видеоға қажетті жақсартылған фотолар дайын емес.']);
                        }

                        continue;
                    }
                    $slots = [];
                }
                $slots = array_values(array_diff($slots, $pending));
                if (! $makeClip && ! $slots) {
                    continue;
                }
                if ($slots && ! filled(config('studio.openai_key'))) {
                    throw ValidationException::withMessages(['enhance' => 'Фото өңдеу үшін OpenAI API кілтін баптаңыз.']);
                }
                $attempt = (string) Str::uuid();
                $correction = $material->photo_state === 'rejected' ? $material->review_note : null;
                if ($makeClip) {
                    DB::table('materials')->where('id', $material->id)->update(['photo_state' => 'queued']);
                    EnhanceMaterial::dispatch($material->id, $attempt, $correction, [], true);

                    continue;
                }
                // Every photo gets its own job, so both photos of a card are generated at the same time.
                $status = $busy ? (json_decode($material->slot_status ?? '[]', true) ?: []) : [];
                foreach ($slots as $name) {
                    $status[$name] = ['state' => 'queued'];
                }
                DB::table('materials')->where('id', $material->id)->update([
                    'photo_state' => $busy ? $material->photo_state : 'queued',
                    'pending_slots' => json_encode([...$pending, ...$slots]),
                    'slot_status' => json_encode($status),
                    ...($busy ? [] : ['review_note' => null]),
                ]);
                foreach ($slots as $name) {
                    EnhanceMaterial::dispatch($material->id, $attempt, $correction, [$name]);
                }
            }
        });

        return back();
    }

    /**
     * Delete a project with everything in it: its materials and client links (database cascades), queued
     * generations, files on this server and the CapCut film record. Files already in PixVerse or the CapCut
     * cloud stay in those accounts.
     */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        DB::table('projects')->where('id', $id)->firstOrFail();
        $materials = DB::table('materials')->where('project_id', $id)->pluck('id')->all();
        DB::transaction(function () use ($id, $materials) {
            $this->forgetQueuedJobs($id, $materials);
            DB::table('projects')->where('id', $id)->delete();
        });
        Storage::disk('local')->deleteDirectory("projects/$id");
        app(CapcutFilm::class)->forget($id);

        return redirect('/projects');
    }

    /**
     * Drop the project's generations that are still waiting in the queue; one already running stops at its next check.
     *
     * @param  list<int>  $materials
     */
    private function forgetQueuedJobs(int $projectId, array $materials): void
    {
        DB::table('jobs')->whereNull('reserved_at')->orderBy('id')->get(['id', 'payload'])->each(function ($job) use ($projectId, $materials) {
            $command = rescue(fn () => unserialize(json_decode($job->payload, true)['data']['command'] ?? '', ['allowed_classes' => [EnhanceMaterial::class, RenderProjectVideo::class]]), null, false);
            if (($command instanceof EnhanceMaterial && in_array($command->materialId, $materials, true))
                || ($command instanceof RenderProjectVideo && $command->projectId === $projectId)) {
                DB::table('jobs')->where('id', $job->id)->delete();
            }
        });
    }

    public function render(Request $request, int $id)
    {
        abort_unless($request->user()->role === 'admin', 403);
        DB::transaction(function () use ($id) {
            $project = DB::table('projects')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (! DB::table('materials')->where('project_id', $id)->where(fn ($q) => $q->whereNotNull('clip')->orWhere('mime', 'like', 'video/%'))->exists()) {
                throw ValidationException::withMessages(['render' => 'Жобада әзірге дайын видео жоқ.']);
            }
            if (! in_array($project->render_status, ['queued', 'running'], true)) {
                DB::table('projects')->where('id', $id)->update(['render_status' => 'queued']);
                RenderProjectVideo::dispatch($id);
            }
        });

        return back();
    }

    /**
     * Download the finished film: it lives in the CapCut cloud, and is streamed through the site under the project's name.
     */
    public function film(Request $request, int $id)
    {
        $project = $this->projects($request)->where('id', $id)->where('render_status', 'ready')->firstOrFail();
        $film = $this->capcutFilm($id);
        if ($film) {
            return $this->downloadMedia($film['original'], $project->name, 'film', 'CapCut');
        }
        abort_unless(Storage::disk('local')->exists("projects/$id/render/film.mp4"), 404);

        return response()->download(Storage::disk('local')->path("projects/$id/render/film.mp4"), $project->name.'.mp4');
    }

    /**
     * Play the finished film straight from CapCut (its links expire, so a fresh one is looked up on each visit).
     */
    public function watchFilm(Request $request, int $id)
    {
        $this->projects($request)->where('id', $id)->where('render_status', 'ready')->firstOrFail();
        $film = $this->capcutFilm($id);
        if ($film) {
            return redirect()->away($film['url']);
        }
        abort_unless(Storage::disk('local')->exists("projects/$id/render/film.mp4"), 404);

        return response()->file(Storage::disk('local')->path("projects/$id/render/film.mp4"), ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @return array{url: string, original: string, cover: ?string}|null
     */
    private function capcutFilm(int $id): ?array
    {
        try {
            return app(CapcutFilm::class)->playback($id);
        } catch (RuntimeException $exception) {
            abort(502, 'CapCut фильмді бермеді: '.$exception->getMessage());
        }
    }

    public function variant(Request $request, int $id, int $item, int $index): BinaryFileResponse
    {
        $this->projects($request)->where('id', $id)->firstOrFail();
        $json = DB::table('materials')->where('project_id', $id)->where('id', $item)->value('photo_variants');
        $path = json_decode($json ?? '[]', true, flags: JSON_THROW_ON_ERROR)[$index] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function media(Request $request, int $id, int $item, string $slot)
    {
        $this->projects($request)->where('id', $id)->firstOrFail();
        $material = DB::table('materials')->where('project_id', $id)->where('id', $item)->first(['name', $slot]);
        $path = $material?->{$slot};
        abort_unless(StudioMedia::exists($path), 404);
        if ($request->boolean('download')) {
            return $this->downloadMedia($path, $material->name, $slot);
        }
        if (StudioMedia::isRemote($path)) {
            return redirect()->away($path);
        }

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Send a material file as an attachment. PixVerse files are streamed through this server,
     * because browsers ignore the download attribute on links to another site.
     */
    private function downloadMedia(string $path, string $name, string $slot, string $source = 'PixVerse')
    {
        $extension = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION)) ?: 'bin';
        $label = ['file' => '', 'second' => ' (қазір)', 'enhanced_file' => ' (жақсартылған)', 'enhanced_second' => ' (қазір, жақсартылған)', 'clip' => ' (видео)'][$slot] ?? '';
        if ($slot === 'film') {
            $extension = 'mp4';
        }
        $filename = trim(preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', $name)).$label.'.'.$extension;
        if (! StudioMedia::isRemote($path)) {
            return response()->download(Storage::disk('local')->path($path), $filename);
        }
        $response = Http::withOptions(['stream' => true])->timeout(600)->get($path);
        abort_unless($response->successful(), 502, $source.' файлды бермеді.');
        $body = $response->toPsrResponse()->getBody();

        return response()->streamDownload(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(1024 * 1024);
                flush();
            }
        }, $filename, array_filter([
            'Content-Type' => $response->header('Content-Type') ?: 'application/octet-stream',
            'Content-Length' => $response->header('Content-Length') ?: null,
            'Cache-Control' => 'private, no-store',
        ]));
    }
}
