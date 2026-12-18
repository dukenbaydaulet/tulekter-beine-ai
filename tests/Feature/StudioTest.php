<?php

namespace Tests\Feature;

use App\Exceptions\CapcutBusyException;
use App\Jobs\EnhanceMaterial;
use App\Jobs\RenderProjectVideo;
use App\Models\User;
use App\Services\CapcutMcp;
use App\Services\StudioMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class StudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_videos_are_assembled_in_capcut_and_served_from_its_cloud(): void
    {
        $this->app->useStoragePath(sys_get_temp_dir().'/studio-film-'.uniqid());
        Storage::fake('local');
        $media = Mockery::mock(StudioMedia::class);
        $media->shouldReceive('upload')->andReturnUsing(fn (string $path) => ['id' => '1', 'url' => 'https://media.pixverse.ai/upload/'.basename($path)]);
        $this->app->instance(StudioMedia::class, $media);
        $calls = [];
        $mcp = Mockery::mock(CapcutMcp::class);
        $mcp->shouldReceive('call')->andReturnUsing(function (string $tool, array $arguments) use (&$calls) {
            $calls[] = [$tool, $arguments];

            return match ($tool) {
                'capcut_attachment_upload' => ['results' => array_map(fn ($file) => str_ends_with($file['file_name'], '.png') || str_ends_with($file['file_name'], '.jpg')
                    ? ['file_id' => $file['file_id'], 'uri' => 'tos-sg/'.md5($file['file_id'])]
                    : ['file_id' => $file['file_id'], 'vid' => 'v'.md5($file['file_id']), 'asset_id' => '77', 'workspace_id' => '72'], $arguments['files'])],
                'capcut_batch_media_url' => ($arguments['media_format'] ?? '') === 'metadata'
                    ? ['media' => array_map(fn ($vid) => ['vid' => $vid, 'duration' => 5.3], $arguments['vids'])]
                    : ['media' => [['url' => 'https://v16.capcut.com/play.mp4', 'original_url' => 'https://v16.capcut.com/original.mp4']]],
                'push_stdraft_snapshot' => ['session_id' => 's-1', 'server_package_id' => 'p-1', 'web_editor_url' => 'https://www.capcut.com/editor/abc'],
                'codeact_render_submit' => ['task_id' => 't-1', 'poll_after_seconds' => 0],
                'codeact_render_query' => ['status' => 'success', 'vid' => 'vrender', 'download_url' => 'https://capcut.example/render.mp4'],
            };
        });
        $this->app->instance(CapcutMcp::class, $mcp);
        Http::fake(['v16.capcut.com/*' => Http::response('film-bytes', 200, ['Content-Type' => 'video/mp4'])]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => '21 орта мектеп · 20 жылдық']);
        $this->post('/projects/1/render')->assertSessionHasErrors('render');
        DB::table('materials')->insert([
            ['project_id' => 1, 'name' => 'Асанов Дарын', 'category' => 'people', 'file' => 'a.jpg', 'clip' => 'https://media.pixverse.ai/a.mp4', 'mime' => 'image/jpeg'],
            ['project_id' => 1, 'name' => 'Мектеп', 'category' => 'school', 'file' => 'https://media.pixverse.ai/school.jpg', 'clip' => 'https://media.pixverse.ai/b.mp4', 'mime' => 'image/jpeg'],
        ]);

        $this->post('/projects/1/render')->assertRedirect();

        $this->assertDatabaseHas('projects', ['id' => 1, 'render_status' => 'ready']);
        $draft = json_decode(collect($calls)->firstWhere(0, 'push_stdraft_snapshot')[1]['stdraft_json'], true);
        $texts = collect($draft['segments'])->where('type', 'TEXT')->pluck('attributes.content');
        $this->assertContains("21 орта мектептің\n".(now()->year - 20)." жылы бітірген\nтүлектері", $texts);
        $this->assertContains("Асанов\nДарын", $texts);
        $this->assertContains('vid://v'.md5('tulekter-material-1-'.md5('https://media.pixverse.ai/a.mp4')), collect($draft['segments'])->pluck('attributes.source'));
        $this->assertSame(['canvas', 'intro'], collect($draft['segments'])->where('layout.layer', '<=', 1)->where('type', 'VIDEO')->pluck('id')->take(2)->all());
        $this->assertSame(6100 + 5300 + 5300 + 8800, $draft['segments'][1]['timeline']['duration.ms']);
        $this->assertSame('https://capcut.example/render.mp4', collect($calls)->where(0, 'capcut_attachment_upload')->last()[1]['files'][0]['download_url']);

        $page = $this->get('/projects/1')->assertOk();
        $this->assertSame('https://www.capcut.com/editor/abc', $page->viewData('page')['props']['film']['editor_url']);
        $this->get('/projects/1/film/watch')->assertRedirect('https://v16.capcut.com/play.mp4');
        $download = $this->get('/projects/1/film');
        $this->assertStringContainsString(rawurlencode('21 орта мектеп · 20 жылдық.mp4'), $download->headers->get('Content-Disposition'));
        $this->assertSame('film-bytes', $download->streamedContent());

        $uploads = count(collect($calls)->where(0, 'capcut_attachment_upload'));
        DB::table('projects')->update(['render_status' => null]);
        $this->post('/projects/1/render');
        $this->assertSame($uploads + 1, count(collect($calls)->where(0, 'capcut_attachment_upload')), 'clips and template files are imported once');
        $this->assertSame(['session_id' => 's-1', 'base_package_id' => 'p-1'], array_intersect_key(collect($calls)->where(0, 'push_stdraft_snapshot')->last()[1], ['session_id' => 1, 'base_package_id' => 1]));
        File::deleteDirectory($this->app->storagePath());
    }

    public function test_a_capcut_gateway_timeout_retries_the_clips_one_at_a_time(): void
    {
        $this->app->useStoragePath(sys_get_temp_dir().'/studio-film-'.uniqid());
        Storage::fake('local');
        $uploads = [];
        $mcp = Mockery::mock(CapcutMcp::class);
        $mcp->shouldReceive('call')->andReturnUsing(function (string $tool, array $arguments) use (&$uploads) {
            if ($tool === 'capcut_attachment_upload') {
                $uploads[] = count($arguments['files']);
                if (count($arguments['files']) > 1 && str_contains($arguments['files'][0]['file_id'], 'material')) {
                    throw new CapcutBusyException('CapCut сервері уақытында жауап бермеді (HTTP 504).');
                }

                return ['results' => array_map(fn ($file) => ['file_id' => $file['file_id'], 'vid' => 'v'.md5($file['file_id'])], $arguments['files'])];
            }

            return match ($tool) {
                'capcut_batch_media_url' => ['media' => []],
                'push_stdraft_snapshot' => ['session_id' => 's-1', 'server_package_id' => 'p-1', 'web_editor_url' => 'https://www.capcut.com/editor/abc'],
                'codeact_render_submit' => ['task_id' => 't-1', 'poll_after_seconds' => 0],
                'codeact_render_query' => ['status' => 'success', 'vid' => 'vrender', 'download_url' => 'https://capcut.example/render.mp4'],
            };
        });
        $this->app->instance(CapcutMcp::class, $mcp);
        $media = Mockery::mock(StudioMedia::class);
        $media->shouldReceive('upload')->andReturnUsing(fn (string $path) => ['id' => '1', 'url' => 'https://media.pixverse.ai/upload/'.basename($path)]);
        $this->app->instance(StudioMedia::class, $media);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Мектеп · 10 жылдық']);
        foreach (range(1, 3) as $number) {
            DB::table('materials')->insert(['project_id' => 1, 'name' => "Түлек $number", 'category' => 'people', 'file' => 'a.jpg', 'clip' => "https://media.pixverse.ai/$number.mp4", 'mime' => 'image/jpeg']);
        }

        $this->post('/projects/1/render');

        $this->assertDatabaseHas('projects', ['id' => 1, 'render_status' => 'ready']);
        $this->assertSame([4, 1, 3, 1, 1, 1, 1], $uploads, 'template files, the timed-out clip batch, each clip again, then the film');
        File::deleteDirectory($this->app->storagePath());
    }

    public function test_deleting_a_project_removes_its_people_photos_files_and_queued_work(): void
    {
        config(['queue.default' => 'database', 'queue.autostart' => false]);
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $client = User::factory()->create();
        $this->actingAs($admin)->post('/projects', ['name' => 'Өшірілетін']);
        $this->post('/projects', ['name' => 'Қалатын']);
        DB::table('project_user')->insert(['project_id' => 1, 'user_id' => $client->id]);
        $gone = DB::table('materials')->insertGetId(['project_id' => 1, 'name' => 'Түлек', 'category' => 'people', 'file' => 'projects/1/a.jpg', 'mime' => 'image/jpeg']);
        $kept = DB::table('materials')->insertGetId(['project_id' => 2, 'name' => 'Түлек', 'category' => 'people', 'file' => 'projects/2/a.jpg', 'mime' => 'image/jpeg']);
        Storage::disk('local')->put('projects/1/a.jpg', 'x');
        Storage::disk('local')->put('projects/2/a.jpg', 'x');
        EnhanceMaterial::dispatch($gone, 'a');
        EnhanceMaterial::dispatch($kept, 'b');
        RenderProjectVideo::dispatch(1);

        $this->actingAs($client)->delete('/projects/1')->assertForbidden();
        $this->actingAs($admin)->delete('/projects/1')->assertRedirect('/projects');

        $this->assertDatabaseMissing('projects', ['id' => 1]);
        $this->assertDatabaseMissing('materials', ['id' => $gone]);
        $this->assertDatabaseMissing('project_user', ['project_id' => 1]);
        $this->assertDatabaseHas('materials', ['id' => $kept]);
        Storage::disk('local')->assertMissing('projects/1/a.jpg');
        Storage::disk('local')->assertExists('projects/2/a.jpg');
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringContainsString('i:'.$kept.';', DB::table('jobs')->value('payload'));
    }

    public function test_invited_login_opens_only_the_invited_project(): void
    {
        $admin = User::factory()->create();
        $admin->role = 'admin';
        $admin->save();
        $this->actingAs($admin)->post('/projects', ['name' => '11 А'])->assertRedirect('/projects/1');
        $this->post('/projects', ['name' => '11 Б'])->assertRedirect('/projects/2');
        $invite = DB::table('projects')->where('id', 1)->value('invite');
        $this->post('/logout');
        $this->get('/join/'.$invite)->assertRedirect('/');
        $this->post('/register')->assertNotFound();
        User::factory()->create(['phone' => '77001234567', 'password' => 'abcd']);
        $this->post('/login', ['phone' => '+7 (700) 123-45-67', 'password' => 'abc'])->assertSessionHasErrors('password');
        $this->post('/login', ['phone' => '+7 (700) 123-45-67', 'password' => 'abcd'])->assertRedirect('/projects/1');
        $this->get('/projects/1')->assertOk();
        $this->get('/projects/2')->assertNotFound();
        $this->post('/projects', ['name' => 'Unauthorized'])->assertForbidden();
        $this->post('/logout');
        $this->post('/login', ['phone' => '+77001234567', 'password' => 'abcd'])->assertRedirect('/projects');
        $this->get('/projects/1')->assertOk();
    }

    public function test_vignette_rejects_video_and_people_require_two_private_photos(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $id = DB::table('projects')->insertGetId(['name' => 'Сынып', 'invite' => 'test']);
        DB::table('project_user')->insert(['user_id' => $user->id, 'project_id' => $id]);
        $url = "/projects/$id/materials";
        $this->actingAs($user)->post($url, ['category' => 'vignette', 'file' => UploadedFile::fake()->create('clip.mp4', 20, 'video/mp4')])->assertSessionHasErrors('file');
        $this->post($url, ['category' => 'gallery', 'file' => UploadedFile::fake()->create('clip.mp4', 20, 'video/mp4')])->assertSessionHasErrors('file');
        $this->post("/projects/$id/render")->assertForbidden();
        $this->post("/projects/$id/materials/1/enhance")->assertForbidden();
        $this->post("/projects/$id/clients")->assertForbidden();
        $data = ['category' => 'people', 'name' => 'Түлек', 'file' => UploadedFile::fake()->image('old.jpg')];
        $this->post($url, $data)->assertSessionHasErrors('second');
        $this->post($url, $data + ['second' => UploadedFile::fake()->image('now.jpg')])->assertSessionHasNoErrors();
        $item = DB::table('materials')->first();
        $this->assertSame('https://media.pixverse.ai/upload%2Ftest-2.jpg', $item->second);
        $this->assertSame(['jpg', 'jpg'], array_column($this->pixverseUploads, 1));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->get("/projects/$id/media/$item->id/second")->assertRedirect('https://media.pixverse.ai/upload%2Ftest-2.jpg');
        Http::fake(['media.pixverse.ai/*' => Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg'])]);
        $download = $this->get("/projects/$id/media/$item->id/second?download=1");
        $download->assertOk()->assertDownload('Tulek (qazir).jpg');
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('Түлек (қазір).jpg'), $download->headers->get('Content-Disposition'));
        $this->assertSame('jpeg-bytes', $download->streamedContent());
        $this->actingAs(User::factory()->create())->get("/projects/$id/media/$item->id/file")->assertNotFound();
    }
}
