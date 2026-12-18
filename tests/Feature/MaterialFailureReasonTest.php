<?php

namespace Tests\Feature;

use App\Jobs\EnhanceMaterial;
use App\Models\User;
use App\Services\QueueAutostart;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

class MaterialFailureReasonTest extends TestCase
{
    use RefreshDatabase;

    private function openAiError(int $status, array $body): RequestException
    {
        return new RequestException(new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], json_encode($body))));
    }

    public function test_exhausted_openai_credits_are_shown_on_the_card(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('materials')->insert(['project_id' => 1, 'category' => 'people', 'name' => 'Photo', 'file' => 'old.jpg', 'mime' => 'image/jpeg', 'photo_state' => 'processing']);

        $error = $this->openAiError(429, ['error' => ['message' => 'You have no credits remaining.', 'code' => 'insufficient_quota']]);
        (new EnhanceMaterial(1, 'attempt'))->failed($error);

        $material = DB::table('materials')->find(1);
        $this->assertSame('failed', $material->photo_state);
        $this->assertStringContainsString('OpenAI балансы бітті', $material->review_note);
    }

    public function test_other_failures_get_a_specific_reason(): void
    {
        $this->assertStringContainsString('лимиті', EnhanceMaterial::failureReason($this->openAiError(429, ['error' => ['code' => 'rate_limit_exceeded']])));
        $this->assertStringContainsString('кілті жарамсыз', EnhanceMaterial::failureReason($this->openAiError(401, [])));
        $this->assertStringContainsString('SSL', EnhanceMaterial::failureReason(new RuntimeException('cURL error 60: SSL certificate problem')));
        $this->assertStringContainsString('PixVerse', EnhanceMaterial::failureReason(new RuntimeException('PixVerse asset download missing.')));
        $this->assertStringContainsString('Өңдеу аяқталмады', EnhanceMaterial::failureReason(null));
        $this->assertSame(
            'PixVerse қатесі: Model "gpt-image-2.0" is not supported for image creation. Allowed models: qwen-image',
            EnhanceMaterial::failureReason(new RuntimeException('PixVerse failed. Error Output: { "error": "Model \"gpt-image-2.0\" is not supported for image creation.\n Allowed models: qwen-image" }')),
        );
        $this->assertStringContainsString('PixVerse аккаунттары', EnhanceMaterial::failureReason(new RuntimeException('PixVerse: { "error": "access key is invalid", "code": 10004 }')));
    }

    public function test_admin_is_warned_when_no_worker_picks_up_queued_jobs(): void
    {
        config(['queue.default' => 'database']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();

        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page->where('queueStalled', false));

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(5)->getTimestamp(), 'created_at' => now()->subMinutes(5)->getTimestamp()]);

        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page->where('queueStalled', true));
    }

    public function test_queued_jobs_start_a_worker_outside_of_tests(): void
    {
        $this->assertTrue(Event::hasListeners(JobQueued::class));
        Cache::forget('queue-autostart');

        QueueAutostart::kick();

        $this->assertFalse(Cache::has('queue-autostart'), 'No worker may be spawned while tests run.');
    }
}
