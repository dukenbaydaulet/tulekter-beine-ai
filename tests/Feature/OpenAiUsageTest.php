<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OpenAiUsage;
use App\Services\StudioPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class OpenAiUsageTest extends TestCase
{
    use RefreshDatabase;

    public function test_tokens_of_each_openai_call_are_counted_and_priced(): void
    {
        config(['studio.openai_key' => 'sk-test']);
        Http::fake(['api.openai.com/*' => Http::response([
            'model' => 'gpt-4.1-mini-2025-04-14',
            'choices' => [['message' => ['content' => '{"approved": true, "note": "Жақсы"}']]],
            'usage' => ['prompt_tokens' => 3000, 'completion_tokens' => 500, 'prompt_tokens_details' => ['cached_tokens' => 1000]],
        ])]);
        $studio = new class extends StudioPhoto
        {
            protected function preview(string $source): string
            {
                return 'data:image/jpeg;base64,AAAA';
            }
        };

        $image = UploadedFile::fake()->image('new.jpg', 400, 300);
        $result = $image->getRealPath();
        $studio->review('old.jpg', $result, 'school');
        $studio->review('old.jpg', $result, 'school');
        $usage = $studio->takeUsage();

        $this->assertSame(2, $usage['calls']);
        $this->assertSame(6000, $usage['input_tokens']);
        $this->assertSame(1000, $usage['output_tokens']);
        $this->assertEqualsWithDelta(2 * (2000 * 0.40 + 1000 * 0.10 + 500 * 1.60) / 1_000_000, $usage['cost_usd'], 1e-9);
        $this->assertFalse($usage['unpriced']);
        $this->assertSame(0, $studio->takeUsage()['calls']);
        $this->assertNull(OpenAiUsage::cost('some-new-model', 10, 0, 10));
    }

    public function test_cards_and_project_show_openai_tokens_and_cost_to_admins(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('materials')->insert([
            ['project_id' => 1, 'category' => 'people', 'name' => 'Aigul', 'file' => 'a.jpg', 'mime' => 'image/jpeg'],
            ['project_id' => 1, 'category' => 'school', 'name' => 'School', 'file' => 'b.jpg', 'mime' => 'image/jpeg'],
        ]);

        OpenAiUsage::record(1, ['calls' => 3, 'input_tokens' => 4000, 'output_tokens' => 200, 'cost_usd' => 0.002]);
        OpenAiUsage::record(1, ['calls' => 1, 'input_tokens' => 1000, 'output_tokens' => 100, 'cost_usd' => 0.0005]);
        OpenAiUsage::record(2, ['calls' => 0]);

        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('materials.0.openai.tokens', 5300)
            ->where('materials.0.openai.calls', 4)
            ->where('materials.0.openai.cost_usd', 0.0025)
            ->where('materials.1.openai', null)
            ->where('openAiUsage.tokens', 5300)
            ->where('openAiUsage.cost_usd', 0.0025));

        $client = User::factory()->create();
        DB::table('project_user')->insert(['project_id' => 1, 'user_id' => $client->id]);
        $this->actingAs($client)->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('openAiUsage', null)
            ->missing('materials.0.openai'));
    }
}
