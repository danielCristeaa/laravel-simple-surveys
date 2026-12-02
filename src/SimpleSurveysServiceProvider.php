<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys;

use DanielCristea\SimpleSurveys\Console\Commands\ExportSurveyTranslationsCommand;
use DanielCristea\SimpleSurveys\Console\Commands\MakeSurveyCommand;
use DanielCristea\SimpleSurveys\Console\Commands\SurveyResultsCommand;
use DanielCristea\SimpleSurveys\Console\Commands\SyncSurveysCommand;
use DanielCristea\SimpleSurveys\Events\SurveyDismissed;
use DanielCristea\SimpleSurveys\Events\SurveyOpened;
use DanielCristea\SimpleSurveys\Events\SurveySeen;
use DanielCristea\SimpleSurveys\Events\SurveySubmitted;
use DanielCristea\SimpleSurveys\Http\Middleware\AuthorizeSimpleSurveys;
use DanielCristea\SimpleSurveys\Services\SurveyAppearanceResolver;
use DanielCristea\SimpleSurveys\Services\SurveyCspNonceResolver;
use DanielCristea\SimpleSurveys\Services\SurveyCsvExporter;
use DanielCristea\SimpleSurveys\Services\SurveyEligibilityResolver;
use DanielCristea\SimpleSurveys\Services\SurveyInteractionHelper;
use DanielCristea\SimpleSurveys\Services\SurveyLifecycleManager;
use DanielCristea\SimpleSurveys\Services\SurveyNotificationDispatcher;
use DanielCristea\SimpleSurveys\Services\SurveyRegistry;
use DanielCristea\SimpleSurveys\Services\SurveyRespondentManager;
use DanielCristea\SimpleSurveys\Services\SurveyResultsAggregator;
use DanielCristea\SimpleSurveys\Services\SurveySerializer;
use DanielCristea\SimpleSurveys\Services\SurveyStatusResolver;
use DanielCristea\SimpleSurveys\Services\SurveySynchronizer;
use DanielCristea\SimpleSurveys\Services\SurveyTrackingContextResolver;
use DanielCristea\SimpleSurveys\Services\SurveyTranslator;
use DanielCristea\SimpleSurveys\Services\SurveyValidator;
use DanielCristea\SimpleSurveys\Services\SurveyWebhookDispatcher;
use DanielCristea\SimpleSurveys\Services\SurveyWebhookPayloadBuilder;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class SimpleSurveysServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('simple-surveys')
            ->hasConfigFile('simple-surveys')
            ->hasTranslations()
            ->hasViews('simple-surveys')
            ->hasMigrations([
                'create_simple_surveys_tables',
                'add_status_override_to_simple_surveys_table',
            ])
            ->hasCommands([
                MakeSurveyCommand::class,
                SyncSurveysCommand::class,
                ExportSurveyTranslationsCommand::class,
                SurveyResultsCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(SurveyRegistry::class);
        $this->app->singleton(SurveyEligibilityResolver::class);
        $this->app->singleton(SurveyInteractionHelper::class);
        $this->app->singleton(SurveyAppearanceResolver::class);
        $this->app->singleton(SurveyTranslator::class);
        $this->app->singleton(SurveyValidator::class);
        $this->app->singleton(SurveyStatusResolver::class);
        $this->app->singleton(SurveySynchronizer::class);
        $this->app->singleton(SurveyResultsAggregator::class);
        $this->app->singleton(SurveyLifecycleManager::class);
        $this->app->singleton(SurveyCsvExporter::class);
        $this->app->singleton(SurveySerializer::class);
        $this->app->singleton(SurveyCspNonceResolver::class);
        $this->app->singleton(SurveyTrackingContextResolver::class);
        $this->app->singleton(SurveyWebhookPayloadBuilder::class);
        $this->app->singleton(SurveyWebhookDispatcher::class);
        $this->app->singleton(SurveyNotificationDispatcher::class);
        $this->app->singleton(SurveyRespondentManager::class);
        $this->app->singleton(SimpleSurveys::class);
    }

    public function packageBooted(): void
    {
        Blade::componentNamespace('DanielCristea\\SimpleSurveys\\View\\Components', 'simple-surveys');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../resources/css/simple-surveys.css' => resource_path('css/simple-surveys.css'),
            ], 'simple-surveys-styles');
        }

        $this->registerCustomerRoutes();
        $this->registerAdminRoutes();
        $this->registerWebhookListeners();
        $this->registerNotificationListeners();
    }

    private function registerWebhookListeners(): void
    {
        Event::listen([
            SurveySeen::class,
            SurveyOpened::class,
            SurveyDismissed::class,
            SurveySubmitted::class,
        ], function (SurveySeen|SurveyOpened|SurveyDismissed|SurveySubmitted $event): void {
            $this->app->make(SurveyWebhookDispatcher::class)->handle($event);
        });
    }

    private function registerNotificationListeners(): void
    {
        Event::listen(SurveySubmitted::class, function (SurveySubmitted $event): void {
            $this->app->make(SurveyNotificationDispatcher::class)->handle($event);
        });
    }

    private function registerCustomerRoutes(): void
    {
        if (! config('simple-surveys.routes.enabled', true)) {
            return;
        }

        $prefix = config('simple-surveys.routes.prefix', 'simple-surveys');
        $resolvedPrefix = is_string($prefix) ? $prefix : 'simple-surveys';

        $middleware = config('simple-surveys.routes.middleware', ['web', 'auth']);
        $resolvedMiddleware = is_array($middleware) ? $middleware : ['web', 'auth'];
        $hasCustomThrottle = $this->hasThrottleMiddleware($resolvedMiddleware);

        $writeMiddleware = $resolvedMiddleware;
        $writeThrottle = $this->resolveThrottleMiddleware('write');

        if ($writeThrottle !== null && ! $hasCustomThrottle) {
            $writeMiddleware[] = $writeThrottle;
        }

        Route::prefix($resolvedPrefix)
            ->middleware($writeMiddleware)
            ->group(__DIR__.'/../routes/web.php');

        $readOnlyMiddleware = array_values(array_filter(
            $resolvedMiddleware,
            static fn (mixed $item): bool => ! is_string($item)
                || ($item !== 'auth' && ! str_starts_with($item, 'auth:')),
        ));

        $readThrottle = $this->resolveThrottleMiddleware('read');

        if ($readThrottle !== null && ! $hasCustomThrottle) {
            $readOnlyMiddleware[] = $readThrottle;
        }

        Route::prefix($resolvedPrefix)
            ->middleware($readOnlyMiddleware)
            ->group(__DIR__.'/../routes/eligible.php');
    }

    private function resolveThrottleMiddleware(string $bucket): ?string
    {
        $throttle = config('simple-surveys.routes.throttle', '60,1');

        if (is_array($throttle)) {
            $throttle = $throttle[$bucket] ?? null;
        }

        if (! is_string($throttle)) {
            return null;
        }

        $trimmed = trim($throttle);

        if ($trimmed === '') {
            return null;
        }

        $prefix = 'simple-surveys-'.$bucket;

        if ($this->isThrottleMiddleware($trimmed)) {
            if (preg_match('/^throttle:\d+,\d+$/', $trimmed) === 1) {
                return $trimmed.','.$prefix;
            }

            return $trimmed;
        }

        if (preg_match('/^\d+,\d+$/', $trimmed) === 1) {
            return 'throttle:'.$trimmed.','.$prefix;
        }

        return 'throttle:'.$trimmed;
    }

    /**
     * @param  array<array-key, mixed>  $middleware
     */
    private function hasThrottleMiddleware(array $middleware): bool
    {
        foreach ($middleware as $item) {
            if ($this->isThrottleMiddleware($item)) {
                return true;
            }
        }

        return false;
    }

    private function isThrottleMiddleware(mixed $middleware): bool
    {
        if ($middleware instanceof ThrottleRequests) {
            return true;
        }

        if (! is_string($middleware)) {
            return false;
        }

        return $middleware === 'throttle'
            || str_starts_with($middleware, 'throttle:')
            || $middleware === ThrottleRequests::class
            || str_starts_with($middleware, ThrottleRequests::class.':')
            || $middleware === ThrottleRequestsWithRedis::class
            || str_starts_with($middleware, ThrottleRequestsWithRedis::class.':');
    }

    private function registerAdminRoutes(): void
    {
        if (! config('simple-surveys.admin.enabled', true)) {
            return;
        }

        $prefix = config('simple-surveys.admin.prefix', 'simple-surveys/admin');
        $middleware = config('simple-surveys.admin.middleware', ['web', 'auth']);
        $resolvedMiddleware = is_array($middleware) ? $middleware : ['web', 'auth'];
        $resolvedMiddleware[] = AuthorizeSimpleSurveys::class;

        Route::prefix(is_string($prefix) ? $prefix : 'simple-surveys/admin')
            ->middleware($resolvedMiddleware)
            ->group(__DIR__.'/../routes/admin.php');
    }
}
