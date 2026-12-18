<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The studio's link to one CapCut account through CapCut's official MCP server (OAuth 2.1 with PKCE and dynamic
 * client registration). The site registers itself as a client for its own callback address, so the same flow works
 * locally and on the production domain. Tokens are kept encrypted with APP_KEY.
 */
class CapcutConnection
{
    public const SERVER = 'https://www.capcut.com/api/external_mcp';

    private const OAUTH = self::SERVER.'/oauth';

    private const SCOPE = 'capcut:mcp';

    /**
     * Start a login: register the callback if needed and return the CapCut sign-in address.
     *
     * @return array{url: string, state: string, verifier: string, client_id: string, redirect_uri: string}
     */
    public function begin(string $redirectUri): array
    {
        $clientId = $this->clientFor($redirectUri);
        $verifier = Str::random(64);
        $state = Str::random(40);
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => self::SCOPE,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => self::SERVER,
        ]);

        return ['url' => self::OAUTH.'/authorize?'.$query, 'state' => $state, 'verifier' => $verifier, 'client_id' => $clientId, 'redirect_uri' => $redirectUri];
    }

    /**
     * Finish a login with the code CapCut sent back to the callback.
     *
     * @param  array{client_id: string, redirect_uri: string, verifier: string}  $pending
     */
    public function complete(string $code, array $pending): void
    {
        $this->storeTokens($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $pending['redirect_uri'],
            'client_id' => $pending['client_id'],
            'code_verifier' => $pending['verifier'],
            'resource' => self::SERVER,
        ]), $pending['client_id']);
    }

    public function connected(): bool
    {
        return $this->read() !== null;
    }

    /**
     * A valid access token, refreshed when it is about to expire.
     */
    public function accessToken(bool $forceRefresh = false): string
    {
        $state = $this->read() ?? throw new RuntimeException('CapCut аккаунты қосылмаған. «⚡ Аккаунттар» бетінде «CapCut аккаунтын қосу» батырмасын басыңыз.');
        if (! $forceRefresh && ($state['expires_at'] ?? 0) > time() + 60) {
            return $state['access_token'];
        }
        if (empty($state['refresh_token'])) {
            throw new RuntimeException('CapCut сессиясының мерзімі бітті. CapCut аккаунтын қайта қосыңыз.');
        }
        $this->storeTokens($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $state['refresh_token'],
            'client_id' => $state['client_id'],
            'resource' => self::SERVER,
        ]), $state['client_id'], $state['refresh_token']);

        return $this->read()['access_token'];
    }

    public function disconnect(): void
    {
        $state = $this->read();
        if ($state) {
            rescue(fn () => Http::asForm()->timeout(15)->post(self::OAUTH.'/revoke', [
                'token' => $state['refresh_token'] ?: $state['access_token'], 'client_id' => $state['client_id'],
            ]), report: false);
        }
        File::delete($this->path());
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private function tokenRequest(array $form): array
    {
        $response = Http::asForm()->acceptJson()->timeout(30)->post(self::OAUTH.'/token', $form);
        if (! $response->successful() || ! $response->json('access_token')) {
            throw new RuntimeException('CapCut кіруді қабылдамады: '.($response->json('error_description') ?? $response->json('error') ?? 'HTTP '.$response->status()));
        }

        return $response->json();
    }

    /**
     * @param  array<string, mixed>  $tokens
     */
    private function storeTokens(array $tokens, string $clientId, ?string $previousRefresh = null): void
    {
        $this->write([
            'client_id' => $clientId,
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? $previousRefresh,
            'expires_at' => time() + (int) ($tokens['expires_in'] ?? 3600),
        ]);
    }

    /**
     * CapCut issues one public client per callback address; it is remembered so later logins reuse it.
     */
    private function clientFor(string $redirectUri): string
    {
        $clients = $this->readFile($this->clientsPath()) ?? [];
        if (isset($clients[$redirectUri])) {
            return $clients[$redirectUri];
        }
        $response = Http::acceptJson()->timeout(30)->post(self::OAUTH.'/register', [
            'client_name' => 'Tulekter Studio',
            'redirect_uris' => [$redirectUri],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => self::SCOPE,
        ]);
        $clientId = $response->json('client_id') ?? throw new RuntimeException('CapCut бұл сайтты тіркемеді: HTTP '.$response->status());
        $clients[$redirectUri] = $clientId;
        $this->writeFile($this->clientsPath(), $clients);

        return $clientId;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(): ?array
    {
        return $this->readFile($this->path());
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function write(array $state): void
    {
        $this->writeFile($this->path(), $state);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readFile(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }
        $data = rescue(fn () => json_decode(Crypt::decryptString(File::get($path)), true), report: false);

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeFile(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)));
    }

    private function path(): string
    {
        return storage_path('app/private/capcut/connection.json');
    }

    private function clientsPath(): string
    {
        return storage_path('app/private/capcut/clients.json');
    }
}
