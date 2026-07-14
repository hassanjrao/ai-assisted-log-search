<?php

namespace Hassanjrao\AiLogSearch\AiClients;

use Hassanjrao\AiLogSearch\Contracts\AiClient;
use Hassanjrao\AiLogSearch\Services\LogFileSearchService;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini driver. Uses the REST generateContent endpoint with a JSON
 * response schema so the model must return the filter shape.
 */
class GeminiClient implements AiClient
{
    /** @var string */
    protected $apiKey;

    /** @var string */
    protected $model;

    /** @var int */
    protected $timeout;

    public function __construct(?string $apiKey = null, ?string $model = null, ?int $timeout = null)
    {
        $this->apiKey  = $apiKey ?: (string) config('ai-log-search.gemini.key');
        $this->model   = $model ?: (string) config('ai-log-search.gemini.model', 'gemini-2.5-flash');
        $this->timeout = $timeout ?: (int) config('ai-log-search.gemini.timeout', 30);
    }

    public function completeJson(string $instruction): ?array
    {
        if ($this->apiKey === '') {
            return null;
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent";

        $response = Http::timeout($this->timeout)
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->post($url, [
                'contents' => [
                    [
                        'role'  => 'user',
                        'parts' => [['text' => $instruction]],
                    ],
                ],
                'generationConfig' => [
                    'temperature'      => 0,
                    'responseMimeType' => 'application/json',
                    'responseSchema'   => $this->schema(),
                ],
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException('Gemini API error: HTTP ' . $response->status());
        }

        $raw = data_get($response->json(), 'candidates.0.content.parts.0.text');
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    protected function schema(): array
    {
        return [
            'type'       => 'OBJECT',
            'properties' => [
                'levels' => [
                    'type'  => 'ARRAY',
                    'items' => ['type' => 'STRING', 'enum' => LogFileSearchService::VALID_LEVELS],
                ],
                'keywords' => [
                    'type'  => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                ],
                'date_from'   => ['type' => 'STRING'],
                'date_to'     => ['type' => 'STRING'],
                'explanation' => ['type' => 'STRING'],
            ],
            'required' => ['explanation'],
        ];
    }
}
