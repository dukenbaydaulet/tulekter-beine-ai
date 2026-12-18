<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PixverseCredits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PixverseCreditsTest extends TestCase
{
    use RefreshDatabase;

    private function fakeUsage(array $pages): PixverseCredits
    {
        $credits = new class($pages) extends PixverseCredits
        {
            public array $requested = [];

            public function __construct(private array $pages) {}

            protected function usagePage(int $page, ?string $token = null): array
            {
                $this->requested[] = $page;

                return $this->pages[$page - 1] ?? [];
            }
        };
        $this->app->instance(PixverseCredits::class, $credits);

        return $credits;
    }

    private function receipt(string $directory, string $kind, int $assetId): void
    {
        File::ensureDirectoryExists($directory);
        File::put($directory.'/receipt.json', json_encode([$kind.'_id' => $assetId, 'model' => 'gpt-image-2.5-sunburst', 'created_at' => now()->toIso8601String()]));
    }

    public function test_cards_and_project_show_what_each_generation_cost(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('pixverse_accounts')->insert(['id' => 'aaaaaaaaaaaa', 'name' => 'anodor4', 'token' => Crypt::encryptString('eyJphoto'), 'is_photo' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('materials')->insert([
            ['project_id' => 1, 'category' => 'people', 'name' => 'Aigul', 'file' => 'a.jpg', 'mime' => 'image/jpeg'],
            ['project_id' => 1, 'category' => 'school', 'name' => 'School', 'file' => 'b.jpg', 'mime' => 'image/jpeg'],
        ]);
        $disk = Storage::disk('local');
        $this->receipt($disk->path('projects/1/enhanced/1/attempt/file'), 'image', 11);
        $this->receipt($disk->path('projects/1/enhanced/1/attempt/second'), 'image', 12);
        $this->receipt($disk->path('projects/1/clips/1/attempt'), 'video', 13);
        $this->receipt($disk->path('projects/1/clips/2/attempt'), 'video', 14);

        $credits = $this->fakeUsage([[
            ['video_id' => 14, 'credits' => -30, 'create_time' => now()->toIso8601String()],
            ['video_id' => 13, 'credits' => 20, 'create_time' => now()->toIso8601String()],
            ['video_id' => 12, 'credits' => 0, 'create_time' => now()->toIso8601String()],
            ['video_id' => 11, 'credits' => 0, 'create_time' => now()->toIso8601String()],
        ]]);
        $this->artisan('studio:credits --scan')->assertSuccessful();

        $this->assertSame(0, PixverseCredits::summary(DB::table('materials')->where('id', 1)->value('credit_log'))['pending']);
        $this->assertSame([1], $credits->requested);
        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('credits', ['image' => 0, 'video' => 50, 'generations' => 4, 'pending' => 0])
            ->where('materials.0.credits', ['image' => 0, 'video' => 20, 'generations' => 3, 'pending' => 0])
            ->where('materials.1.credits', ['image' => 0, 'video' => 30, 'generations' => 1, 'pending' => 0]));
    }

    public function test_unmatched_generations_stay_pending_and_clients_see_no_costs(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('materials')->insert(['project_id' => 1, 'category' => 'people', 'name' => 'Aigul', 'file' => 'a.jpg', 'mime' => 'image/jpeg']);
        $this->receipt(Storage::disk('local')->path('projects/1/enhanced/1/attempt/file'), 'image', 21);
        app(PixverseCredits::class)->record(1, Storage::disk('local')->path('projects/1/enhanced/1/attempt/file'), 'image', 'file');

        $this->fakeUsage([[['video_id' => 99, 'credits' => 5, 'create_time' => now()->toIso8601String()]]]);
        $this->post('/projects/1/credits/sync')->assertSessionHasNoErrors();
        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page->where('credits.pending', 1));

        $client = User::factory()->create();
        DB::table('project_user')->insert(['project_id' => 1, 'user_id' => $client->id]);
        $this->actingAs($client)->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('credits', null)
            ->missing('materials.0.credits'));
        $this->post('/projects/1/credits/sync')->assertForbidden();
    }
}
