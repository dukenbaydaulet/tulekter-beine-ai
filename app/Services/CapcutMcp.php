<?php

namespace App\Services;

use App\Exceptions\CapcutBusyException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Calls tools on CapCut's MCP server over streamable HTTP with the connected account's token.
 */
class CapcutMcp
{
    private int $requestId = 0;

    public function __construct(private CapcutConnection $connection) {}

    /**
     * Run one tool and return its structured result (or the JSON in its text content).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function call(string $tool, array $arguments = [], int $timeout = 120): array
    {
        // Some tools ask which client is calling; others reject any field they do not declare. The calling client is
        // this site's server, so its own operating system is reported ("unknown" is refused by CapCut).
        $accepted = $this->parameters($tool);
        $system = match (PHP_OS_FAMILY) {
            'Windows' => 'windows',
            'Darwin' => 'mac',
            'Linux' => 'linux',
            default => 'unknown',
        };
        foreach (['platform' => 'web', 'OSName' => $system] as $name => $value) {
            if (in_array($name, $accepted, true)) {
                $arguments += [$name => $value];
            }
        }
        // JSON-RPC needs an object here even when there are no arguments.
        $params = ['name' => $tool, 'arguments' => (object) $arguments];
        $response = $this->send('tools/call', $params, $timeout);
        if ($response->status() === 401) {
            $response = $this->send('tools/call', $params, $timeout, true);
        }
        $message = $this->message($response);
        if (isset($message['error'])) {
            throw new RuntimeException('CapCut: '.($message['error']['message'] ?? 'белгісіз қате'));
        }
        $result = $message['result'] ?? [];
        $text = collect($result['content'] ?? [])->where('type', 'text')->pluck('text')->implode("\n");
        if (! empty($result['isError'])) {
            throw new RuntimeException('CapCut: '.($text ?: 'құрал қатемен аяқталды'));
        }
        if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
            return $result['structuredContent'];
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : ['text' => $text];
    }

    /**
     * The argument names a tool declares, read from CapCut's tool list and remembered for a day.
     *
     * @return list<string>
     */
    public function parameters(string $tool): array
    {
        $tools = Cache::get('capcut-mcp-tools');
        if (! $tools) {
            $message = $this->message($this->send('tools/list', (object) [], 60));
            $tools = collect($message['result']['tools'] ?? [])
                ->mapWithKeys(fn (array $tool) => [$tool['name'] => array_keys($tool['inputSchema']['properties'] ?? [])])
                ->all();
            if (! $tools) {
                throw new RuntimeException('CapCut құралдар тізімін бермеді: '.($message['error']['message'] ?? 'бос жауап'));
            }
            Cache::put('capcut-mcp-tools', $tools, now()->addDay());
        }

        return $tools[$tool] ?? [];
    }

    /**
     * @param  array<string, mixed>|object  $params
     */
    private function send(string $method, array|object $params, int $timeout, bool $refresh = false): Response
    {
        return Http::withToken($this->connection->accessToken($refresh))
            ->withHeaders(['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'])
            ->timeout($timeout)
            ->post(CapcutConnection::SERVER, ['jsonrpc' => '2.0', 'id' => ++$this->requestId, 'method' => $method, 'params' => $params]);
    }

    /**
     * The JSON-RPC reply, whether CapCut answered with plain JSON or a server-sent event stream.
     *
     * @return array<string, mixed>
     */
    private function message(Response $response): array
    {
        if ($response->status() === 401) {
            throw new RuntimeException('CapCut кіруді қабылдамады. CapCut аккаунтын қайта қосыңыз.');
        }
        if (in_array($response->status(), [502, 503, 504], true)) {
            throw new CapcutBusyException('CapCut сервері уақытында жауап бермеді (HTTP '.$response->status().').');
        }
        $body = $response->body();
        if (str_contains((string) $response->header('Content-Type'), 'text/event-stream')) {
            $reply = null;
            foreach (preg_split('/\r?\n/', $body) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $data = json_decode(trim(substr($line, 5)), true);
                    if (is_array($data) && ($data['id'] ?? null) === $this->requestId) {
                        $reply = $data;
                    }
                }
            }
            if ($reply !== null) {
                return $reply;
            }
        }
        $data = json_decode($body, true);
        if (! is_array($data)) {
            throw new RuntimeException('CapCut жауабы түсініксіз: HTTP '.$response->status());
        }

        return $data;
    }
}
