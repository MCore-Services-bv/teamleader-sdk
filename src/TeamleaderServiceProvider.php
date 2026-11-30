<?php

namespace McoreServices\TeamleaderSDK;

use Exception;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Livewire\LivewireManager;
use McoreServices\TeamleaderSDK\Connections\ConnectionManager;
use McoreServices\TeamleaderSDK\Connections\DatabaseConnectionStore;
use McoreServices\TeamleaderSDK\Events\RequestSending;
use McoreServices\TeamleaderSDK\Events\ResponseReceived;
use McoreServices\TeamleaderSDK\Listeners\LogApiTraffic;
use McoreServices\TeamleaderSDK\Services\ConfigurationValidator;
use McoreServices\TeamleaderSDK\Tokens\DatabaseTokenStore;
use McoreServices\TeamleaderSDK\Tokens\TokenStore;
use McoreServices\TeamleaderSDK\Webhooks\WebhookController;
use McoreServices\TeamleaderSDK\Webhooks\WebhookUrls;

class TeamleaderServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // Merge config
        $this->mergeConfigFrom(__DIR__.'/../config/teamleader.php', 'teamleader');

        // Where tokens are kept. Bind your own TokenStore to replace it.
        $this->app->singletonIf(TokenStore::class, fn () => new DatabaseTokenStore);

        // Credentials added with teamleader:connections:add
        $this->app->singletonIf(DatabaseConnectionStore::class, fn () => new DatabaseConnectionStore);

        // One SDK instance per connection, built on first use
        $this->app->singleton(ConnectionManager::class, fn () => new ConnectionManager);

        // TeamleaderSDK and the facade resolve the default connection, so
        // single-account code is unchanged
        $this->app->singleton(TeamleaderSDK::class, fn ($app) => $app->make(ConnectionManager::class)->connection());

        // Register facade alias
        $this->app->alias(TeamleaderSDK::class, 'teamleader');
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Publish config
        $this->publishes([
            __DIR__.'/../config/teamleader.php' => config_path('teamleader.php'),
        ], 'teamleader-config');

        // The token, connection and webhook receipt tables. Run with
        // `php artisan migrate`; publishing is only needed to change them.
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'teamleader-migrations');

        // Register commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\Commands\TeamleaderStatusCommand::class,
                Console\Commands\TeamleaderHealthCommand::class,
                Console\Commands\TeamleaderConfigValidateCommand::class,
                Console\Commands\TeamleaderExportUuidsCommand::class,
                Console\Commands\RefreshTokensCommand::class,
                Console\Commands\ConnectionsAddCommand::class,
                Console\Commands\ConnectionsListCommand::class,
                Console\Commands\ConnectionsRemoveCommand::class,
                Console\Commands\ConnectionsRenameCommand::class,
                Console\Commands\ConnectionsExpectCommand::class,
                Console\Commands\ResourcesCommand::class,
                Console\Commands\DescribeCommand::class,
                Console\Commands\ListCommand::class,
                Console\Commands\InfoCommand::class,
                Console\Commands\ExportCommand::class,
                Console\Commands\ImportCommand::class,
                Console\Commands\CallCommand::class,
                Console\Commands\WebhooksSyncCommand::class,
                Console\Commands\WebhooksListCommand::class,
                Console\Commands\WebhooksPruneCommand::class,
            ]);
        }

        $this->registerWebhookRoute();

        $this->scheduleTokenRefresh();

        $this->scheduleWebhookPruning();

        $this->registerTrafficLogging();

        $this->registerPulseCards();

        // Validate configuration on boot (if enabled)
        $this->validateConfigurationOnBoot();
    }

    /**
     * Renew tokens every ten minutes, so a connection nobody uses stays
     * connected and a refused refresh token is found before a real request
     * needs it. Needs the Laravel scheduler to run. Off with
     * teamleader.tokens.auto_refresh = false.
     */
    protected function scheduleTokenRefresh(): void
    {
        if (! config('teamleader.tokens.auto_refresh', true)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('teamleader:tokens:refresh')
                ->everyTenMinutes()
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * Route::teamleaderWebhooks('/webhooks/teamleader'): one POST route,
     * `{uri}/{connection}/{token}`, for every connection. Outside CSRF
     * protection — Teamleader posts from outside the application.
     */
    protected function registerWebhookRoute(): void
    {
        Router::macro('teamleaderWebhooks', function (string $uri = '/webhooks/teamleader') {
            /** @var Router $this */
            return $this->post(rtrim($uri, '/').'/{connection}/{token}', WebhookController::class)
                ->where(['connection' => '[^/]+', 'token' => '[^/]+'])
                ->name(WebhookUrls::ROUTE)
                ->withoutMiddleware([ValidateCsrfToken::class]);
        });
    }

    /**
     * Remove webhook receipts older than teamleader.webhooks.receipts.keep_days,
     * daily — only in an application that registered the webhook route.
     */
    protected function scheduleWebhookPruning(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (! config('teamleader.webhooks.receipts.enabled', true)
                || (int) config('teamleader.webhooks.receipts.keep_days', 30) <= 0
                || WebhookUrls::route() === null) {
                return;
            }

            $schedule->command('teamleader:webhooks:prune')
                ->daily()
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * Log request and response bodies when the configuration asks for it.
     *
     * Implemented as event listeners, so logging and any listener of your own
     * see exactly the same (sanitised) data.
     */
    protected function registerTrafficLogging(): void
    {
        if (config('teamleader.logging.log_requests')) {
            Event::listen(RequestSending::class, [LogApiTraffic::class, 'requestSending']);
        }

        if (config('teamleader.logging.log_responses')) {
            Event::listen(ResponseReceived::class, [LogApiTraffic::class, 'responseReceived']);
        }
    }

    /**
     * The Laravel Pulse cards: `<livewire:teamleader.requests />`,
     * `<livewire:teamleader.connections />` and `<livewire:teamleader.callers />`.
     *
     * Only when Pulse is installed: laravel/pulse is a suggestion, not a
     * dependency, and nothing under src/Pulse is loaded without it. The
     * recorders are added to config/pulse.php by the application.
     */
    protected function registerPulseCards(): void
    {
        if (! class_exists(\Laravel\Pulse\Pulse::class) || ! class_exists(LivewireManager::class)) {
            return;
        }

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'teamleader');

        $this->callAfterResolving('livewire', function (LivewireManager $livewire) {
            $livewire->component('teamleader.requests', Pulse\Livewire\Requests::class);
            $livewire->component('teamleader.connections', Pulse\Livewire\Connections::class);
            $livewire->component('teamleader.callers', Pulse\Livewire\Callers::class);
        });
    }

    /**
     * Validate SDK configuration on application boot
     *
     * This method runs automatic configuration validation when the application boots.
     * It's designed to catch configuration issues early in development and production.
     *
     * Behavior:
     * - Only runs if explicitly enabled via config: teamleader.validate_on_boot
     * - Logs warnings for invalid configuration (does not throw exceptions)
     * - Logs critical errors for missing required configuration
     * - In production: only validates critical configuration
     * - In development: performs comprehensive validation
     *
     * Configuration:
     * Set in config/teamleader.php or .env:
     *   'validate_on_boot' => env('TEAMLEADER_VALIDATE_ON_BOOT', false)
     *   TEAMLEADER_VALIDATE_ON_BOOT=true
     */
    protected function validateConfigurationOnBoot(): void
    {
        // Only validate if explicitly enabled
        if (! config('teamleader.validate_on_boot', false)) {
            return;
        }

        try {
            $validator = new ConfigurationValidator;
            $result = $validator->validate();

            // Environment-specific validation depth
            $environment = $this->app->environment();
            $isProduction = $environment === 'production';

            if (! $result->isValid()) {
                // Configuration has errors
                $errorCount = $result->getErrorCount();
                $errors = implode(', ', array_slice($result->errors, 0, 3)); // First 3 errors

                if ($isProduction) {
                    // In production, log critical errors but don't break the app
                    Log::critical('Teamleader SDK configuration invalid', [
                        'error_count' => $errorCount,
                        'errors' => $result->errors,
                        'environment' => $environment,
                        'validation_summary' => $result->getSummary(),
                    ]);
                } else {
                    // In development, be more verbose
                    Log::error('Teamleader SDK configuration validation failed', [
                        'error_count' => $errorCount,
                        'warning_count' => $result->getWarningCount(),
                        'errors' => $result->errors,
                        'warnings' => $result->warnings,
                        'environment' => $environment,
                        'suggestions' => $validator->getSuggestions(),
                    ]);

                    // Optionally show in console during development
                    if ($this->app->runningInConsole() && config('app.debug')) {
                        echo "\n\033[0;31m[Teamleader SDK] Configuration validation failed!\033[0m\n";
                        echo "Errors: {$errors}\n";
                        echo "Run: php artisan teamleader:config:validate for details\n\n";
                    }
                }
            } elseif ($result->hasWarnings()) {
                // Configuration is valid but has warnings
                $warningCount = $result->getWarningCount();

                if (! $isProduction) {
                    // Only log warnings in non-production
                    Log::warning('Teamleader SDK configuration has warnings', [
                        'warning_count' => $warningCount,
                        'warnings' => $result->warnings,
                        'environment' => $environment,
                        'suggestions' => $validator->getSuggestions(),
                    ]);
                }
            } else {
                // Configuration is completely valid
                Log::debug('Teamleader SDK configuration validated successfully', [
                    'environment' => $environment,
                    'validated_at' => now()->toIso8601String(),
                ]);
            }

        } catch (Exception $e) {
            // Don't let validation errors break the application
            Log::error('Teamleader SDK configuration validation encountered an error', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null,
            ]);
        }
    }

    /**
     * Get the services provided by the provider
     */
    public function provides(): array
    {
        return [
            TeamleaderSDK::class,
            'teamleader',
        ];
    }
}
