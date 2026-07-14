<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Route registration
    |--------------------------------------------------------------------------
    |
    | The package registers its routes under this prefix, wrapped in the given
    | middleware stack. The package's own Authorize middleware is always
    | appended after this stack (see "Authorization" in the README).
    |
    */

    'route_prefix' => 'ai-log-search',

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Log directory
    |--------------------------------------------------------------------------
    |
    | Directory scanned for *.log files. Defaults to storage/logs. Only base
    | file names are ever accepted from the client; path traversal is blocked.
    |
    */

    'log_dir' => null, // null => storage_path('logs')

    /*
    |--------------------------------------------------------------------------
    | AI driver
    |--------------------------------------------------------------------------
    |
    | How natural-language prompts are turned into structured filters.
    |
    | Supported: "gemini", "openai", "none".
    |
    | "openai" works with any OpenAI-compatible chat-completions endpoint
    | (OpenAI, Azure OpenAI, Groq, Ollama, LM Studio, ...) via base_url.
    | "none" skips AI entirely and searches the prompt as a plain keyword —
    | the page still works without any API key.
    |
    */

    'driver' => env('AI_LOG_SEARCH_DRIVER', 'none'),

    'gemini' => [
        'key'     => env('AI_LOG_SEARCH_GEMINI_KEY', env('GEMINI_API_KEY')),
        'model'   => env('AI_LOG_SEARCH_GEMINI_MODEL', 'gemini-2.5-flash'),
        'timeout' => 30,
    ],

    'openai' => [
        'key'      => env('AI_LOG_SEARCH_OPENAI_KEY', env('OPENAI_API_KEY')),
        'model'    => env('AI_LOG_SEARCH_OPENAI_MODEL', 'gpt-4o-mini'),
        'base_url' => env('AI_LOG_SEARCH_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'timeout'  => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Search limits
    |--------------------------------------------------------------------------
    |
    | Bounds that keep a single request fast on very large files. The scan
    | resumes across requests via a byte offset ("Load older" in the UI).
    |
    */

    'limits' => [
        'entries_per_page' => 200,        // max matching entries per request
        'byte_budget'      => 52428800,   // max bytes scanned per request (50 MB)
        'max_block_len'    => 6000,       // max chars of one entry returned
        'max_block_lines'  => 300,        // max lines kept per entry (stack traces)
        'max_message_len'  => 400,        // max chars of the one-line summary
    ],

    /*
    |--------------------------------------------------------------------------
    | Redaction
    |--------------------------------------------------------------------------
    |
    | When enabled, emails, bearer tokens, obvious secrets and long digit runs
    | are masked in returned entries before they reach the browser.
    |
    */

    'redact' => true,
];
