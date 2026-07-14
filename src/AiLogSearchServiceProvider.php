<?php

namespace Hassanjrao\AiLogSearch;

use Hassanjrao\AiLogSearch\AiClients\GeminiClient;
use Hassanjrao\AiLogSearch\AiClients\OpenAiClient;
use Hassanjrao\AiLogSearch\Contracts\AiClient;
use Hassanjrao\AiLogSearch\Services\LogFileSearchService;
use Hassanjrao\AiLogSearch\Services\LogQueryInterpreter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AiLogSearchServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/ai-log-search.php', 'ai-log-search');

        $this->app->bind(AiClient::class, function () {
            switch (config('ai-log-search.driver')) {
                case 'gemini':
                    return new GeminiClient();
                case 'openai':
                    return new OpenAiClient();
                default:
                    return null; // "none" → keyword-only fallback
            }
        });

        $this->app->bind(LogQueryInterpreter::class, function ($app) {
            return new LogQueryInterpreter($app->make(AiClient::class));
        });

        $this->app->bind(LogFileSearchService::class, function () {
            return new LogFileSearchService();
        });
    }

    public function boot()
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'ai-log-search');

        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/ai-log-search.php' => config_path('ai-log-search.php'),
            ], 'ai-log-search-config');

            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/ai-log-search'),
            ], 'ai-log-search-views');
        }
    }

    protected function registerRoutes()
    {
        Route::group([
            'prefix'     => config('ai-log-search.route_prefix', 'ai-log-search'),
            'middleware' => array_merge(
                (array) config('ai-log-search.middleware', ['web']),
                [Http\Middleware\Authorize::class]
            ),
            'as'         => 'ai-log-search.',
        ], function () {
            $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        });
    }
}
