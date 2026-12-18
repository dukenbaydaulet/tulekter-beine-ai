<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GenerationSettings;
use App\Services\PixverseCatalog;
use App\Services\StudioPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class GenerationSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PixverseCatalog::class, new class extends PixverseCatalog
        {
            public function all(): array
            {
                return [
                    'image' => [['id' => 'gpt-image-2.5-sunburst', 'name' => 'GPT Image 2.5 Sunburst', 'qualities' => ['1080p', '1440p'], 'ratios' => ['1:1', '3:4']]],
                    'video' => [['id' => 'pixverse-v7', 'name' => 'PixVerse V7', 'qualities' => ['720p', '1080p'], 'ratios' => ['16:9', '9:16'], 'durations' => [5, 8]]],
                    'template_qualities' => ['540p', '720p'],
                ];
            }
        });
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'photo' => ['account' => 'photo', 'model' => 'gpt-image-2.5-sunburst', 'quality' => '1440p', 'aspect_ratio' => '3:4', 'relax_mode' => true, 'prompt' => 'Restore gently'],
            'video' => ['account' => 'photo', 'model' => 'pixverse-v7', 'quality' => '1080p', 'aspect_ratio' => 'auto', 'duration' => 8, 'relax_mode' => false, 'prompt' => '', 'template_quality' => '720p'],
        ], $overrides);
    }

    public function test_admin_saves_supported_settings_and_sees_them_on_the_project(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();

        $this->post('/projects/1/settings', $this->payload())->assertSessionHasNoErrors();

        $settings = GenerationSettings::forProject(1);
        $this->assertSame('1440p', $settings['photo']['quality']);
        $this->assertTrue($settings['photo']['relax_mode']);
        $this->assertSame(8, $settings['video']['duration']);
        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('settings.photo.prompt', 'Restore gently')
            ->missing('catalog')
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload->where('catalog.template_qualities', ['540p', '720p'])));
    }

    public function test_options_the_model_does_not_offer_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();

        $this->post('/projects/1/settings', $this->payload(['photo' => ['model' => 'gpt-image-2.0']]))->assertSessionHasErrors('photo.model');
        $this->post('/projects/1/settings', $this->payload(['photo' => ['quality' => '2160p'], 'video' => ['duration' => 30, 'template_quality' => '1080p']]))
            ->assertSessionHasErrors(['photo.quality', 'video.duration', 'video.template_quality']);
        $this->actingAs(User::factory()->create())->post('/projects/1/settings', $this->payload())->assertForbidden();
    }

    public function test_settings_shape_the_pixverse_commands(): void
    {
        $studio = app(StudioPhoto::class);

        $image = $studio->imageArguments('old.jpg', '3:4', 'Restore', ['model' => 'gpt-image-2.5-sunburst', 'quality' => '1440p', 'relax_mode' => true]);
        $this->assertSame(['create', 'image', '--image', 'old.jpg', '--model', 'gpt-image-2.5-sunburst', '--aspect-ratio', '3:4', '--prompt', 'Restore', '--quality', '1440p', '--relax-mode'], $image);

        $video = $studio->motion('school', ['school.jpg'], ['model' => 'pixverse-v7', 'quality' => '720p', 'aspect_ratio' => '9:16', 'duration' => 8, 'relax_mode' => true, 'prompt' => 'Fly over']);
        $this->assertSame(['create', 'video', '--model', 'pixverse-v7', '--image', 'school.jpg', '--prompt', 'Fly over', '--quality', '720p', '--duration', '8', '--aspect-ratio', '9:16', '--relax-mode'], $video);

        config(['studio.growup' => '335104003407232']);
        $people = $studio->motion('people', ['past.jpg', 'now.jpg'], ['template_quality' => '540p']);
        $this->assertSame(['create', 'template', '--template-id', '335104003407232', '--image', 'past.jpg', 'now.jpg', '--quality', '540p'], $people);
    }

    public function test_access_key_runs_the_cli_apart_from_any_browser_login(): void
    {
        $storage = sys_get_temp_dir().'/studio-storage-'.uniqid();
        $this->app->useStoragePath($storage);

        $environment = StudioPhoto::pixverse(['account', 'info'], 'api-access-key')->getEnv();
        $this->assertSame('api-access-key', $environment['PIXVERSE_ACCESS_KEY']);
        $this->assertStringStartsWith(storage_path('app/private/pixverse-accounts/'), $environment['USERPROFILE']);

        $environment = StudioPhoto::pixverse(['account', 'info'], 'eyJlogin.token')->getEnv();
        $this->assertArrayNotHasKey('PIXVERSE_ACCESS_KEY', $environment);
        $this->assertSame('eyJlogin.token', json_decode(File::get($environment['USERPROFILE'].'/.pixverse/internal.json'), true)['credentials']['global']['token']);

        $environment = StudioPhoto::pixverse(['account', 'info'])->getEnv();
        $this->assertSame(getenv('USERPROFILE'), $environment['USERPROFILE'] ?? false, 'Without any saved account the CLI keeps its own login.');

        $_ENV['OPENAI_API_KEY'] = 'sk-secret';
        $environment = StudioPhoto::pixverse(['account', 'info'], 'eyJlogin.token')->getEnv();
        unset($_ENV['OPENAI_API_KEY']);
        $this->assertFalse($environment['OPENAI_API_KEY'], 'App secrets from .env must not reach the CLI.');
        $this->assertSame(getenv('PATH'), $environment['PATH'], 'Inside web requests Node.js needs the system PATH and SYSTEMROOT to reach the network.');
        File::deleteDirectory($storage);
    }
}
