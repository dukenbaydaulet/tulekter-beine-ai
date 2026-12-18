<?php

namespace Tests\Feature;

use App\Jobs\EnhanceMaterial;
use App\Models\User;
use App\Services\StudioPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MaterialActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_slot_and_section_actions_queue_only_the_selected_work(): void
    {
        Queue::fake();
        config(['studio.openai_key' => 'test']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();
        foreach (['people', 'people', 'school', 'vignette'] as $category) {
            DB::table('materials')->insert(['project_id' => 1, 'category' => $category, 'name' => 'Photo', 'file' => 'old.jpg', 'second' => $category === 'people' ? 'new.jpg' : null, 'mime' => 'image/jpeg']);
        }
        $this->post('/projects/1/materials/1/enhance', ['action' => 'photo', 'slot' => 'second'])->assertSessionHasNoErrors();
        Queue::assertPushed(EnhanceMaterial::class, fn ($job) => $job->materialId === 1 && $job->slots === ['second'] && ! $job->makeClip);
        DB::table('materials')->where('id', 2)->update(['enhanced_file' => 'past.jpg']);
        $this->post('/projects/1/materials/2/enhance', ['action' => 'video'])->assertSessionHasErrors('enhance');
        $this->post('/projects/1/sections/people/process', ['action' => 'video'])->assertRedirect();
        Queue::assertPushed(EnhanceMaterial::class, 1);
        DB::table('materials')->where('id', 2)->update(['enhanced_second' => 'present.jpg']);
        config(['studio.openai_key' => null]);
        $this->post('/projects/1/sections/people/process', ['action' => 'video'])->assertSessionHasNoErrors();
        $this->post('/projects/1/sections/people/process', ['action' => 'video'])->assertSessionHasNoErrors();
        Queue::assertPushed(EnhanceMaterial::class, 2);
        Queue::assertPushed(EnhanceMaterial::class, fn ($job) => $job->materialId === 2 && $job->makeClip && $job->slots === []);
        $this->post('/projects/1/materials/4/enhance', ['action' => 'video'])->assertUnprocessable();
        $this->assertDatabaseHas('materials', ['id' => 3, 'photo_state' => 'original']);
        $this->actingAs(User::factory()->create())->post('/projects/1/sections/school/process', ['action' => 'video'])->assertForbidden();
    }

    public function test_each_photo_of_a_card_is_its_own_job_and_the_last_one_settles_the_card(): void
    {
        Queue::fake();
        config(['studio.openai_key' => 'test']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('materials')->insert(['project_id' => 1, 'category' => 'people', 'name' => 'Photo', 'file' => 'old.jpg', 'second' => 'new.jpg', 'mime' => 'image/jpeg']);

        $this->post('/projects/1/materials/1/enhance', ['action' => 'photo', 'slot' => 'file'])->assertSessionHasNoErrors();
        $this->post('/projects/1/materials/1/enhance', ['action' => 'photo', 'slot' => 'second'])->assertSessionHasNoErrors();
        $this->post('/projects/1/materials/1/enhance', ['action' => 'photo', 'slot' => 'file'])->assertSessionHasNoErrors();
        $this->post('/projects/1/materials/1/enhance', ['action' => 'video'])->assertSessionHasNoErrors();

        Queue::assertPushed(EnhanceMaterial::class, 2);
        Queue::assertPushed(EnhanceMaterial::class, fn ($job) => $job->slots === ['file']);
        Queue::assertPushed(EnhanceMaterial::class, fn ($job) => $job->slots === ['second']);
        $this->assertSame(['file', 'second'], json_decode(DB::table('materials')->value('pending_slots'), true));

        $this->app->instance(StudioPhoto::class, new class extends StudioPhoto
        {
            public function restore(string $source, string $category, string $directory, ?string $correction = null, array $settings = [], ?string $token = null): string
            {
                return 'https://media.pixverse.ai/'.basename($source);
            }

            public function review(string $original, string $result, string $category, ?string $ratio = null): array
            {
                return basename($result) === 'new.jpg' ? ['approved' => false, 'note' => 'Гүлдер жоқ'] : ['approved' => true, 'note' => 'Жақсы'];
            }
        });

        $this->app->call([new EnhanceMaterial(1, 'attempt', slots: ['file']), 'handle']);
        $material = DB::table('materials')->first();
        $this->assertSame('https://media.pixverse.ai/old.jpg', $material->enhanced_file);
        $this->assertSame('queued', $material->photo_state, 'The other photo is still waiting.');
        $this->assertSame(['second'], json_decode($material->pending_slots, true));

        $this->app->call([new EnhanceMaterial(1, 'attempt', slots: ['second']), 'handle']);
        $this->app->call([new EnhanceMaterial(1, 'attempt', slots: ['second']), 'handle']);
        $material = DB::table('materials')->first();
        $this->assertNull($material->enhanced_second);
        $this->assertSame('rejected', $material->photo_state);
        $this->assertSame("Жақсы\nГүлдер жоқ", $material->review_note);
        $this->assertNull($material->pending_slots);
    }

    public function test_a_failed_photo_does_not_stop_the_other_photo_of_the_card(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('materials')->insert(['project_id' => 1, 'category' => 'people', 'name' => 'Photo', 'file' => 'old.jpg', 'second' => 'new.jpg', 'mime' => 'image/jpeg', 'photo_state' => 'processing',
            'pending_slots' => json_encode(['file', 'second']), 'slot_status' => json_encode(['file' => ['state' => 'processing'], 'second' => ['state' => 'processing']])]);

        (new EnhanceMaterial(1, 'attempt', slots: ['file']))->failed(new \RuntimeException('boom'));
        $material = DB::table('materials')->first();
        $this->assertSame('processing', $material->photo_state);
        $this->assertSame(['second'], json_decode($material->pending_slots, true));

        (new EnhanceMaterial(1, 'attempt', slots: ['second']))->failed(new \RuntimeException('boom'));
        $this->assertSame('failed', DB::table('materials')->value('photo_state'));
    }
}
