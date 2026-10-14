<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use App\Services\ConversationManager;
use App\Services\ToolExecutor;
use App\Services\OpenAIAssistant;
use App\Services\OllamaApiClient;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ConversationManager::class, function ($app) {
            return new ConversationManager();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('teleprompter-join', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });
    }
}
