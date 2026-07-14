<?php

namespace Hassanjrao\AiLogSearch\Services;

use Hassanjrao\AiLogSearch\Contracts\AiClient;
use Illuminate\Support\Facades\Log;

/**
 * Translates a natural-language log request ("errors that happened today",
 * "entries related to PaymentJob") into a structured filter for
 * LogFileSearchService.
 *
 * The model NEVER reads the log file — it only turns the prompt into a
 * filter. The deterministic search then applies that filter to the (huge)
 * file. When no AI client is configured (driver "none") or the provider
 * fails, the raw prompt is used as a plain keyword so the page still works.
 */
class LogQueryInterpreter
{
    /** @var AiClient|null */
    protected $ai;

    public function __construct(?AiClient $ai = null)
    {
        $this->ai = $ai;
    }

    /**
     * @param  string      $prompt   Free-text request from the operator.
     * @param  string|null $fileDate The selected file's date (Y-m-d) for context.
     * @return array{levels:array,keywords:array,date_from:?string,date_to:?string,explanation:string}
     */
    public function interpret(string $prompt, ?string $fileDate = null): array
    {
        $prompt = trim($prompt);
        if ($prompt === '' || $this->ai === null) {
            return $this->fallback($prompt, $this->ai === null);
        }

        try {
            $decoded = $this->ai->completeJson($this->instruction($prompt, $fileDate));

            if (!is_array($decoded)) {
                return $this->fallback($prompt);
            }

            return [
                'levels'      => (array) ($decoded['levels'] ?? []),
                'keywords'    => (array) ($decoded['keywords'] ?? []),
                'date_from'   => $decoded['date_from'] ?? null,
                'date_to'     => $decoded['date_to'] ?? null,
                'explanation' => trim((string) ($decoded['explanation'] ?? '')),
            ];
        } catch (\Throwable $e) {
            Log::warning('ai-log-search: query interpretation failed', ['error' => $e->getMessage()]);

            return $this->fallback($prompt);
        }
    }

    protected function instruction(string $prompt, ?string $fileDate): string
    {
        $today = date('Y-m-d');
        $fileDateLine = $fileDate ? "The selected log file is for the date: {$fileDate}." : '';
        $levels = implode(', ', LogFileSearchService::VALID_LEVELS);

        return <<<PROMPT
You convert a request about application log files into a structured search filter. Today is {$today}. {$fileDateLine}

Produce a JSON object with:
- "levels": log levels to include, from this set only: {$levels}. For "errors" use ["ERROR","CRITICAL"]. For "warnings" use ["WARNING"]. Leave empty for all levels.
- "keywords": substrings that must ALL appear in a matching log entry (e.g. a job/class name, an id, a phrase). Extract concrete identifiers from the request. Leave empty if none.
- "date_from" / "date_to": timestamps in "YYYY-MM-DD HH:MM:SS" if the request implies a time window (e.g. "today", "last hour"); otherwise null. Use the selected file's date as the day when the request says "today".
- "explanation": one short sentence describing the filter, for the operator.

Only extract what the request states. Do not invent keywords.

Request:
"{$prompt}"
PROMPT;
    }

    /**
     * When interpretation is unavailable, fall back to a plain keyword search
     * on the raw prompt so the feature still works.
     */
    protected function fallback(string $prompt, bool $noDriver = false): array
    {
        if ($prompt === '') {
            $explanation = 'No request provided.';
        } elseif ($noDriver) {
            $explanation = 'AI is not configured; searching for the text as-is.';
        } else {
            $explanation = 'Could not interpret the request with AI; searching for the text as-is.';
        }

        return [
            'levels'      => [],
            'keywords'    => $prompt !== '' ? [$prompt] : [],
            'date_from'   => null,
            'date_to'     => null,
            'explanation' => $explanation,
        ];
    }
}
