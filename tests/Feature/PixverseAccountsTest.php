<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GenerationSettings;
use App\Services\PixverseAccounts;
use App\Services\PixverseCatalog;
use App\Services\PixverseCredits;
use App\Services\StudioPhoto;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PixverseAccountsTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/studio-accounts-'.uniqid();
        $this->app->useStoragePath($this->storage);
        $this->app->instance(PixverseAccounts::class, new class extends PixverseAccounts
        {
            protected function fetchInfo(string $token): ?array
            {
                return match ($token) {
                    'eyJphoto' => ['username' => 'anidorkz4', 'plan' => 'Ultra', 'credits' => 14830],
                    'eyJvideo1' => ['username' => 'video-one', 'plan' => 'Pro', 'credits' => 900],
                    'eyJvideo2' => ['username' => 'video-two', 'plan' => 'Free', 'credits' => 30],
                    default => null,
                };
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /**
     * @return list<array{id: string, name: string, token: string, username: string, added_at: string}>
     */
    private function addAccounts(): array
    {
        $this->post('/accounts', ['name' => 'anodor4', 'token' => 'eyJphoto'])->assertSessionHasNoErrors();
        $this->post('/accounts', ['name' => 'Видео 1', 'token' => 'eyJvideo1'])->assertSessionHasNoErrors();
        $this->post('/accounts', ['name' => 'Видео 2', 'token' => 'eyJvideo2'])->assertSessionHasNoErrors();

        return app(PixverseAccounts::class)->saved();
    }

    public function test_admin_adds_named_accounts_to_the_database_and_picks_defaults(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $accounts = app(PixverseAccounts::class);

        $this->assertSame(['id' => 'photo', 'token' => null], $accounts->video());
        $this->post('/accounts', ['name' => 'Bad', 'token' => 'bad-token'])->assertSessionHasErrors('token');
        $this->post('/accounts', ['token' => 'eyJphoto'])->assertSessionHasErrors('name');
        [$photo, $first, $second] = $this->addAccounts();

        $this->assertSame('anodor4', $photo['name']);
        $this->assertSame(['id' => $photo['id'], 'token' => 'eyJphoto'], $accounts->video());
        $stored = DB::table('pixverse_accounts')->where('id', $first['id'])->first();
        $this->assertSame('Видео 1', $stored->name);
        $this->assertStringNotContainsString('eyJvideo1', $stored->token);

        $this->post('/accounts/'.$second['id'].'/default/video')->assertRedirect();
        $this->post('/accounts/'.$first['id'].'/default/photo')->assertRedirect();
        $this->assertSame(['id' => $second['id'], 'token' => 'eyJvideo2'], $accounts->video());
        $this->assertSame('eyJvideo1', $accounts->token('photo'));

        $this->get('/accounts')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accounts.0.name', 'anodor4')
            ->where('accounts.1.photo', true)
            ->where('accounts.2.video', true)
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->where('balances.'.$photo['id'].'.credits', 14830)
                ->where('balances.'.$first['id'].'.username', 'video-one')
                ->where('balances.'.$second['id'].'.credits', 30)));

        $this->post('/accounts', ['name' => 'Негізгі', 'token' => 'eyJphoto'])->assertSessionHasNoErrors();
        $this->assertSame('Негізгі', $accounts->saved()[0]['name']);
        $this->delete('/accounts/'.$second['id'])->assertRedirect();
        $this->assertCount(2, $accounts->saved());
        $this->assertSame($first['id'], $accounts->video()['id']);
        $this->actingAs(User::factory()->create())->get('/accounts')->assertForbidden();
    }

    public function test_each_account_calls_pixverse_with_its_own_token(): void
    {
        Http::fake(['app-api.pixverse.ai/*' => Http::response(['ErrCode' => 0, 'Resp' => ['image' => ['used' => 1, 'limit' => 8], 'video' => ['used' => 0, 'limit' => 8], 'shared_pool' => true]])]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->addAccounts();

        StudioPhoto::pixverse(['account', 'slots', '--json'])->mustRun();
        StudioPhoto::pixverse(['account', 'slots', '--json'], 'eyJvideo1')->mustRun();

        $tokens = Http::recorded()->map(fn ($pair) => $pair[0]->header('token')[0] ?? null)->all();
        $this->assertSame(['eyJphoto', 'eyJvideo1'], $tokens);
    }

    public function test_video_credits_are_looked_up_in_the_account_that_made_them(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        [, $video] = $this->addAccounts();
        $videoId = $video['id'];
        $this->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('materials')->insert(['project_id' => 1, 'category' => 'school', 'name' => 'School', 'file' => 'a.jpg', 'mime' => 'image/jpeg']);
        foreach ([['image', 31, 'photo'], ['video', 32, $videoId]] as [$kind, $assetId, $account]) {
            $directory = $this->storage.'/receipt-'.$assetId;
            File::ensureDirectoryExists($directory);
            File::put($directory.'/receipt.json', json_encode([$kind.'_id' => $assetId, 'created_at' => now()->toIso8601String()]));
            app(PixverseCredits::class)->record(1, $directory, $kind, null, $account);
        }

        $credits = new class extends PixverseCredits
        {
            public array $tokens = [];

            protected function usagePage(int $page, ?string $token = null): array
            {
                $this->tokens[] = $token;

                return $token === 'eyJvideo1'
                    ? [['video_id' => 32, 'credits' => 40, 'create_time' => now()->toIso8601String()]]
                    : [['video_id' => 31, 'credits' => 0, 'create_time' => now()->toIso8601String()]];
            }
        };

        $this->assertSame(2, $credits->sync());
        $this->assertEqualsCanonicalizing(['eyJphoto', 'eyJvideo1'], $credits->tokens);
        $this->assertSame(['image' => 0, 'video' => 40, 'generations' => 2, 'pending' => 0], PixverseCredits::summary(DB::table('materials')->value('credit_log')));
    }

    public function test_local_server_keeps_a_writable_temp_folder_for_the_cli(): void
    {
        $this->assertContains('TEMP', ServeCommand::$passthroughVariables);
        $this->assertContains('TMP', ServeCommand::$passthroughVariables);
    }

    public function test_each_project_picks_its_photo_and_video_account_from_the_same_list(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        [$photo, $first, $second] = $this->addAccounts();
        $this->post('/accounts/'.$first['id'].'/default/video')->assertRedirect();
        $this->post('/projects', ['name' => 'Class'])->assertRedirect();
        $this->app->instance(PixverseCatalog::class, new class extends PixverseCatalog
        {
            public function all(): array
            {
                return ['image' => [], 'video' => [], 'template_qualities' => []];
            }
        });
        $settings = GenerationSettings::defaults();
        $this->assertSame($photo['id'], $settings['photo']['account']);
        $this->assertSame($first['id'], $settings['video']['account']);

        $settings['photo']['account'] = $second['id'];
        $settings['video']['account'] = $photo['id'];
        $this->post('/projects/1/settings', ['photo' => ['account' => 'missing'] + $settings['photo'], 'video' => $settings['video']])->assertSessionHasErrors('photo.account');
        $this->post('/projects/1/settings', $settings)->assertSessionHasNoErrors();

        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('settings.photo.account', $second['id'])
            ->loadDeferredProps('accounts', fn (AssertableInertia $reload) => $reload
                ->where('accounts.0.name', 'anodor4')
                ->where('accounts.0.username', 'anidorkz4')
                ->where('accounts.1.credits', 900)
                ->where('accounts.2.name', 'Видео 2')));

        $this->post('/projects/1/materials', ['category' => 'school', 'file' => UploadedFile::fake()->image('school.jpg')])->assertSessionHasNoErrors();
        $this->assertSame('eyJvideo2', end($this->pixverseUploads)[2]);
    }

    public function test_an_unreachable_pixverse_is_not_reported_as_a_bad_token(): void
    {
        $network = PixverseAccounts::failureReason('{ "error": "Request failed due to a network error: POST https://app-api.pixverse.ai/creative_platform/account/info" }');
        $this->assertStringContainsString('желі қатесі', $network);
        $this->assertSame(PixverseAccounts::TOKEN_REJECTED, PixverseAccounts::failureReason('{ "error": "access key is invalid" }'));

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->addAccounts();
        $accounts = new class extends PixverseAccounts
        {
            protected function fetchInfo(string $token): ?array
            {
                return ['error' => 'offline'];
            }
        };
        $id = $accounts->photoId();
        $this->assertSame(['error' => 'offline'], $accounts->info($id, true));
        $this->assertNull(cache('pixverse-account-'.$id), 'Errors must not be cached.');
    }
}
