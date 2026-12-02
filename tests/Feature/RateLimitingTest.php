<?php

declare(strict_types=1);

use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\SimpleSurveysServiceProvider;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\Tests\Support\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

function reRegisterCustomerRoutes(): void
{
    $provider = new SimpleSurveysServiceProvider(app());
    $registerCustomerRoutes = new ReflectionMethod($provider, 'registerCustomerRoutes');
    $registerCustomerRoutes->invoke($provider);

    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->refreshActionLookups();
}

function customerRouteMiddleware(string $routeName): array
{
    $route = Route::getRoutes()->getByName($routeName);

    expect($route)->toBeInstanceOf(RoutingRoute::class);

    /** @var RoutingRoute $route */
    return $route->gatherMiddleware();
}

it('defaults routes.throttle to 60,1 and registers separate read and write throttle buckets on customer routes', function (): void {
    expect(config('simple-surveys.routes.throttle'))->toBe('60,1');

    foreach (['simple-surveys.eligible', 'simple-surveys.widget'] as $readRoute) {
        expect(customerRouteMiddleware($readRoute))->toContain('throttle:60,1,simple-surveys-read');
    }

    foreach ([
        'simple-surveys.impression',
        'simple-surveys.open',
        'simple-surveys.responses.store',
        'simple-surveys.dismiss',
    ] as $writeRoute) {
        expect(customerRouteMiddleware($writeRoute))->toContain('throttle:60,1,simple-surveys-write');
    }

    expect(customerRouteMiddleware('simple-surveys.admin.index'))
        ->not->toContain('throttle:60,1,simple-surveys-read')
        ->not->toContain('throttle:60,1,simple-surveys-write');
});

it('returns 429 Too Many Requests when custom throttle limit is exceeded across all customer endpoints', function (string $method, string $routeName, array $params, array $payload): void {
    config()->set('simple-surveys.routes.throttle', '2,1');
    reRegisterCustomerRoutes();

    $user = User::create(['name' => 'Rate Limited', 'email' => 'rate-limited@example.com']);

    SimpleSurveys::register(
        Survey::make('rate-test')
            ->questions([
                Question::text('feedback', 'Feedback'),
            ])
    );

    $url = route($routeName, $params);

    $first = $this->actingAs($user)->json($method, $url, $payload);
    $second = $this->actingAs($user)->json($method, $url, $payload);
    $third = $this->actingAs($user)->json($method, $url, $payload);

    expect($first->status())->not->toBe(429)
        ->and($second->status())->not->toBe(429);

    $third->assertTooManyRequests();
})->with([
    'eligible' => ['GET', 'simple-surveys.eligible', [], []],
    'widget' => ['GET', 'simple-surveys.widget', [], []],
    'open' => ['POST', 'simple-surveys.open', ['surveyKey' => 'rate-test'], []],
    'impression' => ['POST', 'simple-surveys.impression', ['surveyKey' => 'rate-test'], []],
    'responses' => ['POST', 'simple-surveys.responses.store', ['surveyKey' => 'rate-test'], ['answers' => ['feedback' => 'Nice']]],
    'dismiss' => ['POST', 'simple-surveys.dismiss', ['surveyKey' => 'rate-test'], ['source' => 'banner']],
]);

it('supports explicit throttle prefix without double-prefixing', function (): void {
    config()->set('simple-surveys.routes.throttle', 'throttle:2,1');
    reRegisterCustomerRoutes();

    expect(customerRouteMiddleware('simple-surveys.eligible'))
        ->toContain('throttle:2,1,simple-surveys-read')
        ->not->toContain('throttle:throttle:2,1');

    expect(customerRouteMiddleware('simple-surveys.open'))
        ->toContain('throttle:2,1,simple-surveys-write')
        ->not->toContain('throttle:throttle:2,1');

    $user = User::create(['name' => 'Explicit Prefix', 'email' => 'prefix@example.com']);
    SimpleSurveys::register(Survey::make('prefix-test')->questions([Question::text('q', 'Q')]));

    $this->actingAs($user)->postJson(route('simple-surveys.open', 'prefix-test'))->assertOk();
    $this->actingAs($user)->postJson(route('simple-surveys.open', 'prefix-test'))->assertOk();
    $this->actingAs($user)->postJson(route('simple-surveys.open', 'prefix-test'))->assertTooManyRequests();
});

it('supports named RateLimiter definitions', function (): void {
    RateLimiter::for('simple-surveys-custom', static function (Request $request): Limit {
        return Limit::perMinute(2)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
    });

    config()->set('simple-surveys.routes.throttle', 'simple-surveys-custom');
    reRegisterCustomerRoutes();

    expect(customerRouteMiddleware('simple-surveys.eligible'))->toContain('throttle:simple-surveys-custom')
        ->and(customerRouteMiddleware('simple-surveys.impression'))->toContain('throttle:simple-surveys-custom');

    $user = User::create(['name' => 'Named Limiter', 'email' => 'named@example.com']);
    SimpleSurveys::register(Survey::make('named-test')->questions([Question::text('q', 'Q')]));

    $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertOk();
    $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertOk();
    $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertTooManyRequests();
});

it('disables rate limiting when routes.throttle is null, false, or empty', function (mixed $disabledValue): void {
    config()->set('simple-surveys.routes.throttle', $disabledValue);
    reRegisterCustomerRoutes();

    $eligibleMiddleware = customerRouteMiddleware('simple-surveys.eligible');
    $openMiddleware = customerRouteMiddleware('simple-surveys.open');

    foreach ([$eligibleMiddleware, $openMiddleware] as $stack) {
        $hasThrottle = collect($stack)->contains(
            static fn (mixed $item): bool => is_string($item) && ($item === 'throttle' || str_starts_with($item, 'throttle:'))
        );
        expect($hasThrottle)->toBeFalse();
    }

    $user = User::create(['name' => 'Unlimited', 'email' => 'unlimited@example.com']);
    SimpleSurveys::register(Survey::make('unlimited-test')->questions([Question::text('q', 'Q')]));

    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.open', 'unlimited-test'))->assertOk();
    }
})->with([
    'null' => [null],
    'false' => [false],
    'empty string' => [''],
]);

it('does not duplicate throttle middleware when routes.middleware already includes one', function (string $existingThrottle): void {
    config()->set('simple-surveys.routes.middleware', ['web', 'auth', $existingThrottle]);
    config()->set('simple-surveys.routes.throttle', '60,1');
    reRegisterCustomerRoutes();

    foreach (['simple-surveys.eligible', 'simple-surveys.open'] as $routeName) {
        $stack = customerRouteMiddleware($routeName);

        expect($stack)->toContain($existingThrottle)
            ->and($stack)->not->toContain('throttle:60,1,simple-surveys-read')
            ->and($stack)->not->toContain('throttle:60,1,simple-surveys-write');
    }
})->with([
    'bare throttle alias' => ['throttle'],
    'prefixed throttle alias' => ['throttle:10,1'],
    'ThrottleRequests class' => [ThrottleRequests::class],
    'ThrottleRequests::using' => [ThrottleRequests::using('api')],
    'ThrottleRequestsWithRedis class' => [ThrottleRequestsWithRedis::class],
    'ThrottleRequestsWithRedis::with' => [ThrottleRequestsWithRedis::with(15, 1)],
]);

it('isolates read and write throttle buckets and supports independent array limits', function (): void {
    config()->set('simple-surveys.routes.throttle', [
        'read' => '2,1',
        'write' => '2,1',
    ]);
    reRegisterCustomerRoutes();

    $user = User::create(['name' => 'Split Bucket', 'email' => 'split-bucket@example.com']);

    SimpleSurveys::register(
        Survey::make('split-bucket-survey')
            ->questions([Question::text('feedback', 'Feedback')])
    );

    // Exhaust the read bucket on GET /eligible
    $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertOk();
    $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertOk();
    $this->actingAs($user)->getJson(route('simple-surveys.eligible'))->assertTooManyRequests();

    // Write bucket is unaffected — user can still submit cleanly
    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'split-bucket-survey'), [
            'answers' => ['feedback' => 'Still works!'],
        ])
        ->assertCreated();
});
