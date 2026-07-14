<?php

namespace Hassanjrao\AiLogSearch\AiClients;

use Hassanjrao\AiLogSearch\Contracts\AiClient;
use Illuminate\Support\Facades\Http;

/**
 * Driver for any OpenAI-compatible chat-completions endpoint (OpenAI, Azure,
 * Groq, Ollama, LM Studio, ...). Point base_url at the provider and go.
 */
class OpenAiClient implements AiClient
{
    /** @var string */
    protected $apiKey;

    /** @var string */
    protected $model;

    /** @var string */
    protected $baseUrl;

    /** @var int */
    protected $timeout;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?string $baseUrl = null,
        ?int $timeout = null
    ) {
        $this->apiKey  = $apiKey ?: (string) config('ai-log-search.openai.key');
        $this->model   = $model ?: (string) config('ai-log-search.openai.model', 'gpt-4o-mini');
        $this->baseUrl = rtrim($baseUrl ?: (string) config('ai-log-search.openai.base_url', 'https://api.openai.com/v1'), '/');
        $this->timeout = $timeout ?: (int) config('ai-log-search.openai.timeout', 30);
    }

    public function completeJson(string $instruction): ?array
    {
        $http = Http::timeout($this->timeout);

        if ($this->apiKey !== '') {
            $http = $http->withHeaders(['Authorization' => 'Bearer ' . $this->apiKey]);
        }

        $response = $http->post($this->baseUrl . '/chat/completions', [
            'model'    => $this->model,
            'messages' => [
                [
                    'role'    => 'system',
                    'content' => 'You respond with a single JSON object only. No prose, no markdown fences.',
                ],
                [
                    'role'    => 'user',
                    'content' => $instruction,
                ],
            ],
            'temperature'     => 0,
            'response_format' => ['type' => 'json_object'],
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException('OpenAI-compatible API error: HTTP ' . $response->status());
        }

        $raw = data_get($response->json(), 'choices.0.message.content');
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
