<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CapcutConnection;
use App\Services\CapcutMcp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CapcutConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath(sys_get_temp_dir().'/capcut-test-'.uniqid());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->app->storagePath());
        parent::tearDown();
    }

    public function test_admin_links_capcut_through_oauth_and_tools_use_the_token(): void
    {
        Http::fake([
            'www.capcut.com/api/external_mcp/oauth/register' => Http::response(['client_id' => 'client-1']),
            'www.capcut.com/api/external_mcp/oauth/token' => Http::sequence()
                ->push(['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600])
                ->push(['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600]),
            'www.capcut.com/api/external_mcp' => Http::sequence()
                ->push(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => [
                    ['name' => 'capcut_get_profile', 'inputSchema' => ['properties' => []]],
                    ['name' => 'capcut_batch_media_url', 'inputSchema' => ['properties' => ['vids' => [], 'platform' => [], 'OSName' => []]]],
                ]]])
                ->push("event: message\ndata: ".json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [['type' => 'text', 'text' => '{"nickname":"Studio KZ"}']]]])."\n\n", 200, ['Content-Type' => 'text/event-stream'])
                ->push('', 401)
                ->push(['jsonrpc' => '2.0', 'id' => 4, 'result' => ['structuredContent' => ['ok' => true]]]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $redirect = $this->actingAs($admin)->get('/capcut/connect');
        $location = $redirect->headers->get('Location');
        $this->assertStringStartsWith('https://www.capcut.com/api/external_mcp/oauth/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('client-1', $query['client_id']);
        $this->assertSame(url('/capcut/callback'), $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);

        $this->get('/capcut/callback?code=abc&state=wrong')->assertRedirect('/accounts')->assertSessionHasErrors('capcut');
        $this->get('/capcut/connect');
        $state = session('capcut_login')['state'];
        $this->get('/capcut/callback?code=abc&state='.$state)->assertRedirect('/accounts')->assertSessionHasNoErrors();

        $stored = File::get(storage_path('app/private/capcut/connection.json'));
        $this->assertStringNotContainsString('access-1', $stored);
        $this->assertSame(['nickname' => 'Studio KZ'], app(CapcutMcp::class)->call('capcut_get_profile'));
        $this->assertSame(['ok' => true], app(CapcutMcp::class)->call('capcut_batch_media_url', ['vids' => ['v1']]));

        Http::assertSent(fn (Request $request) => $request->url() === CapcutConnection::SERVER && $request->hasHeader('Authorization', 'Bearer access-2')
            && json_decode($request->body(), true)['params']['arguments'] === ['vids' => ['v1'], 'platform' => 'web', 'OSName' => strtolower(PHP_OS_FAMILY) === 'darwin' ? 'mac' : strtolower(PHP_OS_FAMILY)]);
        Http::assertSent(fn (Request $request) => $request->url() === CapcutConnection::SERVER && str_contains($request->body(), '"name":"capcut_get_profile"')
            && str_contains($request->body(), '"arguments":{}'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth/token') && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh-1');
        Http::assertSentCount(7);
    }

    public function test_only_admins_link_capcut_and_disconnect_forgets_the_token(): void
    {
        Http::fake(['*' => Http::response([])]);
        $this->actingAs(User::factory()->create())->get('/capcut/connect')->assertForbidden();
        File::ensureDirectoryExists(storage_path('app/private/capcut'));
        File::put(storage_path('app/private/capcut/connection.json'), Crypt::encryptString(json_encode(['client_id' => 'c', 'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => time() + 3600])));
        $this->assertTrue(app(CapcutConnection::class)->connected());
        $this->actingAs(User::factory()->create(['role' => 'admin']))->delete('/capcut')->assertRedirect();
        $this->assertFalse(app(CapcutConnection::class)->connected());
    }
}
