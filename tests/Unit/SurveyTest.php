<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use DanielCristea\SimpleSurveys\Enums\SurveyStatus;
use DanielCristea\SimpleSurveys\Enums\WidgetIconPreset;
use DanielCristea\SimpleSurveys\PageContext;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\WidgetIcon;
use Illuminate\Database\Eloquent\Builder;

it('builds a survey with sensible defaults', function (): void {
    $survey = Survey::make('onboarding-feedback');

    expect($survey->key())->toBe('onboarding-feedback')
        ->and($survey->getTitle())->toBe('Onboarding Feedback')
        ->and($survey->getBannerText())->toBe('Onboarding Feedback')
        ->and($survey->getDescription())->toBeNull()
        ->and($survey->getSubmitLabel())->toBe('Submit')
        ->and($survey->getThankYouMessage())->toBe('Thank you for your feedback!')
        ->and($survey->isDismissible())->toBeTrue()
        ->and($survey->getPriority())->toBe(0)
        ->and($survey->status())->toBe(SurveyStatus::Active)
        ->and($survey->isActive())->toBeTrue();
});

it('computes survey status from flags and date windows', function (): void {
    $now = CarbonImmutable::parse('2026-11-15 12:00:00');

    $draft = Survey::make('draft-survey')->draft();
    $closed = Survey::make('closed-survey')->closed();
    $scheduled = Survey::make('future-survey')->startsAt('2026-12-01 00:00:00');
    $expired = Survey::make('past-survey')->until('2026-11-01 00:00:00');
    $running = Survey::make('running-survey')->activeBetween('2026-11-01 00:00:00', '2026-11-30 23:59:59');

    expect($draft->status($now))->toBe(SurveyStatus::Draft)
        ->and($closed->status($now))->toBe(SurveyStatus::Closed)
        ->and($scheduled->status($now))->toBe(SurveyStatus::Scheduled)
        ->and($expired->status($now))->toBe(SurveyStatus::Closed)
        ->and($running->status($now))->toBe(SurveyStatus::Active)
        ->and($running->isActive($now))->toBeTrue()
        ->and($expired->isActive($now))->toBeFalse();
});

it('registers questions and guards against duplicate keys', function (): void {
    $survey = Survey::make('product-pulse')
        ->title('Product Pulse')
        ->banner('Quick 2-question survey!')
        ->target(function (Builder $query): void {
            $query->where('plan', 'pro');
        })
        ->questions([
            Question::rating('score', 'Score')->required(),
            Question::textarea('notes', 'Notes')->maxLength(500),
        ]);

    expect($survey->getQuestions())->toHaveCount(2)
        ->and($survey->question('score')?->label())->toBe('Score')
        ->and($survey->question('missing'))->toBeNull()
        ->and($survey->getTargetQueryCallback())->not->toBeNull();

    expect(fn () => $survey->addQuestion(Question::text('score', 'Duplicate')))
        ->toThrow(InvalidArgumentException::class);
});

it('throws when survey key is empty', function (): void {
    expect(fn () => Survey::make(''))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects invalid survey keys containing dots, slashes, spaces, or uppercase characters', function (string $invalidKey): void {
    expect(fn () => Survey::make($invalidKey))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'with slash' => ['onboarding/v2'],
    'with dot' => ['survey.v1'],
    'with space' => ['my survey'],
    'uppercase' => ['MySurvey'],
    'leading hyphen' => ['-survey'],
    'leading underscore' => ['_survey'],
]);

it('accepts valid lowercase alphanumeric, hyphen, and underscore survey keys', function (string $validKey): void {
    expect(Survey::make($validKey)->key())->toBe($validKey);
})->with([
    ['onboarding-feedback'],
    ['q1_nps_2026'],
    ['a'],
    ['2026-pulse'],
]);

it('configures reprompt cooldowns and evaluates dismissal expiration accurately', function (): void {
    $dismissedAt = CarbonImmutable::parse('2026-11-01 12:00:00');

    $neverReprompt = Survey::make('once');
    expect($neverReprompt->getRepromptAfter())->toBeNull()
        ->and($neverReprompt->isDismissalExpired($dismissedAt, $dismissedAt->addYear()))->toBeFalse();

    $byDays = Survey::make('days')->repromptAfterDays(14);
    expect($byDays->getRepromptAfter()?->totalDays)->toEqual(14)
        ->and($byDays->isDismissalExpired($dismissedAt, $dismissedAt->addDays(13)->addHours(23)))->toBeFalse()
        ->and($byDays->isDismissalExpired($dismissedAt, $dismissedAt->addDays(14)))->toBeTrue()
        ->and($byDays->isDismissalExpired($dismissedAt, $dismissedAt->addDays(20)))->toBeTrue();

    $byHours = Survey::make('hours')->repromptAfterHours(6);
    expect($byHours->isDismissalExpired($dismissedAt, $dismissedAt->addHours(5)))->toBeFalse()
        ->and($byHours->isDismissalExpired($dismissedAt, $dismissedAt->addHours(6)))->toBeTrue();

    $byMinutes = Survey::make('minutes')->repromptAfterMinutes(30);
    expect($byMinutes->isDismissalExpired($dismissedAt, $dismissedAt->addMinutes(29)))->toBeFalse()
        ->and($byMinutes->isDismissalExpired($dismissedAt, $dismissedAt->addMinutes(30)))->toBeTrue();

    $byInterval = Survey::make('interval')->repromptAfter(CarbonInterval::weeks(1));
    expect($byInterval->isDismissalExpired($dismissedAt, $dismissedAt->addDays(6)))->toBeFalse()
        ->and($byInterval->isDismissalExpired($dismissedAt, $dismissedAt->addDays(7)))->toBeTrue();

    $cleared = Survey::make('cleared')->repromptAfter(5)->repromptAfter(null);
    expect($cleared->getRepromptAfter())->toBeNull();

    expect(fn () => Survey::make('bad-days')->repromptAfterDays(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Survey::make('bad-hours')->repromptAfterHours(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Survey::make('bad-minutes')->repromptAfterMinutes(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Survey::make('bad-interval')->repromptAfter(CarbonInterval::seconds(0)))->toThrow(InvalidArgumentException::class);
});

it('matches routes and url paths with wildcard support and exclusions', function (): void {
    $untargeted = Survey::make('global');
    expect($untargeted->hasPageTargeting())->toBeFalse()
        ->and($untargeted->matchesPage(new PageContext('home', '/')))->toBeTrue();

    $routeTargeted = Survey::make('billing-survey')
        ->onRoutes(['billing.*', 'dashboard'])
        ->exceptRoutes('billing.webhook');

    expect($routeTargeted->hasPageTargeting())->toBeTrue()
        ->and($routeTargeted->getOnRoutes())->toBe(['billing.*', 'dashboard'])
        ->and($routeTargeted->getExceptRoutes())->toBe(['billing.webhook'])
        ->and($routeTargeted->matchesPage(null))->toBeTrue()
        ->and($routeTargeted->matchesPage(new PageContext('billing.invoices', 'billing/invoices')))->toBeTrue()
        ->and($routeTargeted->matchesPage(new PageContext('dashboard', 'dashboard')))->toBeTrue()
        ->and($routeTargeted->matchesPage(new PageContext('billing.webhook', 'billing/webhook')))->toBeFalse()
        ->and($routeTargeted->matchesPage(new PageContext('settings.profile', 'settings')))->toBeFalse();

    $pathTargeted = Survey::make('path-survey')
        ->onPaths(['/app/*', '/'])
        ->exceptPaths('/app/checkout/*');

    expect($pathTargeted->getOnPaths())->toBe(['app/*', '/'])
        ->and($pathTargeted->getExceptPaths())->toBe(['app/checkout/*'])
        ->and($pathTargeted->matchesPage(new PageContext(null, '/')))->toBeTrue()
        ->and($pathTargeted->matchesPage(new PageContext(null, '/app/reports')))->toBeTrue()
        ->and($pathTargeted->matchesPage(new PageContext(null, '/app/checkout/step-1')))->toBeFalse()
        ->and($pathTargeted->matchesPage(new PageContext(null, '/pricing')))->toBeFalse();

    $exclusionOnly = Survey::make('no-admin')
        ->exceptRoutes('admin.*')
        ->exceptPaths('/checkout');

    expect($exclusionOnly->matchesPage(new PageContext('home', '/')))->toBeTrue()
        ->and($exclusionOnly->matchesPage(new PageContext('admin.users', 'admin/users')))->toBeFalse()
        ->and($exclusionOnly->matchesPage(new PageContext('shop.checkout', '/checkout')))->toBeFalse();
});

it('configures banner icon fluently and validates invalid inputs', function (): void {
    $defaultSurvey = Survey::make('default-icon');
    expect($defaultSurvey->getIcon())->toBeNull();

    $presetSurvey = Survey::make('preset-icon')->icon('sparkles');
    expect($presetSurvey->getIcon()?->preset)->toBe(WidgetIconPreset::Sparkles);

    $enumSurvey = Survey::make('enum-icon')->icon(WidgetIconPreset::Heart);
    expect($enumSurvey->getIcon()?->preset)->toBe(WidgetIconPreset::Heart);

    $assetSurvey = Survey::make('asset-icon')->icon('/images/survey-badge.png');
    expect($assetSurvey->getIcon()?->isAsset())->toBeTrue()
        ->and($assetSurvey->getIcon()?->assetPath)->toBe('images/survey-badge.png');

    $hiddenSurvey = Survey::make('hidden-icon')->withoutIcon();
    expect($hiddenSurvey->getIcon()?->isNone())->toBeTrue();

    $resetSurvey = Survey::make('reset-icon')->icon(WidgetIcon::none())->icon(null);
    expect($resetSurvey->getIcon())->toBeNull();

    expect(fn () => Survey::make('invalid-icon')->icon('https://evil.test/icon.svg'))
        ->toThrow(InvalidArgumentException::class);
});

it('validates conditional question references and detects circular dependencies', function (): void {
    $valid = Survey::make('valid-conditional')->questions([
        Question::rating('score', 'Score')->required(),
        Question::radio('category', 'Category')
            ->options(['ux' => 'UX', 'other' => 'Other'])
            ->when('score', '<=', 3)
            ->required(),
        Question::text('other_detail', 'Please specify')
            ->when('category', 'other')
            ->required(),
    ]);

    expect($valid->getQuestions())->toHaveCount(3);

    // Unknown referenced question key
    expect(fn () => Survey::make('unknown-ref')->questions([
        Question::text('reason', 'Reason')->when('nonexistent', 'yes'),
    ]))->toThrow(InvalidArgumentException::class, 'unknown condition question [nonexistent]');

    // Direct 2-node cycle
    expect(fn () => Survey::make('two-cycle')->questions([
        Question::text('a', 'A')->when('b', 'yes'),
        Question::text('b', 'B')->when('a', 'yes'),
    ]))->toThrow(InvalidArgumentException::class, 'Circular question condition');

    // 3-node cycle
    expect(fn () => Survey::make('three-cycle')->questions([
        Question::text('a', 'A')->when('c', 'yes'),
        Question::text('b', 'B')->when('a', 'yes'),
        Question::text('c', 'C')->when('b', 'yes'),
    ]))->toThrow(InvalidArgumentException::class, 'Circular question condition');
});
