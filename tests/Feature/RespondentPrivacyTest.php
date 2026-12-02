<?php

declare(strict_types=1);

use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Models\SurveyAnswer;
use DanielCristea\SimpleSurveys\Models\SurveyDismissal;
use DanielCristea\SimpleSurveys\Models\SurveyImpression;
use DanielCristea\SimpleSurveys\Models\SurveyOpen;
use DanielCristea\SimpleSurveys\Models\SurveyResponse;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\Tests\Support\UlidUser;
use DanielCristea\SimpleSurveys\Tests\Support\User;
use DanielCristea\SimpleSurveys\Tests\Support\UuidUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('forgets all survey data for a respondent without affecting other users', function (): void {
    $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);

    SimpleSurveys::register(
        Survey::make('csat')
            ->title('CSAT')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
                Question::textarea('notes', 'Notes'),
            ])
    );

    SimpleSurveys::register(
        Survey::make('nps')
            ->title('NPS')
            ->questions([
                Question::rating('score', 'Score')->scale(0, 10)->required(),
            ])
    );

    // Alice completes csat (impression + open + response with 2 answers) and dismisses nps (impression + open + dismissal)
    $this->actingAs($alice)->postJson(route('simple-surveys.impression', 'csat'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.open', 'csat'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.responses.store', 'csat'), [
        'answers' => ['score' => 5, 'notes' => 'Great!'],
    ])->assertCreated();

    $this->actingAs($alice)->postJson(route('simple-surveys.impression', 'nps'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.open', 'nps'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.dismiss', 'nps'))->assertOk();

    // Bob interacts with both surveys
    $this->actingAs($bob)->postJson(route('simple-surveys.impression', 'csat'))->assertOk();
    $this->actingAs($bob)->postJson(route('simple-surveys.open', 'csat'))->assertOk();
    $this->actingAs($bob)->postJson(route('simple-surveys.responses.store', 'csat'), [
        'answers' => ['score' => 4, 'notes' => 'Solid'],
    ])->assertCreated();

    $this->actingAs($bob)->postJson(route('simple-surveys.impression', 'nps'))->assertOk();
    $this->actingAs($bob)->postJson(route('simple-surveys.open', 'nps'))->assertOk();
    $this->actingAs($bob)->postJson(route('simple-surveys.dismiss', 'nps'))->assertOk();

    expect(SurveyAnswer::query()->count())->toBe(4);

    // 1 response + 1 dismissal + 2 opens + 2 impressions = 6 activity rows
    $deleted = SimpleSurveys::forgetRespondent($alice);

    expect($deleted)->toBe(6)
        ->and(SurveyResponse::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyDismissal::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyOpen::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyImpression::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyResponse::query()->forRespondent($bob)->count())->toBe(1)
        ->and(SurveyDismissal::query()->forRespondent($bob)->count())->toBe(1)
        ->and(SurveyOpen::query()->forRespondent($bob)->count())->toBe(2)
        ->and(SurveyImpression::query()->forRespondent($bob)->count())->toBe(2)
        ->and(SurveyAnswer::query()->count())->toBe(2)
        ->and(SimpleSurveys::forgetRespondent(new User))->toBe(0);
});

it('anonymizes a respondent while scrubbing PII metadata and preserving aggregate metrics', function (): void {
    $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'plan' => 'enterprise']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'plan' => 'free']);

    SimpleSurveys::resolveTrackingContext(static fn ($request, $user): array => [
        'plan' => $user->plan,
        'email' => $user->email,
    ]);

    SimpleSurveys::register(
        Survey::make('product-pulse')
            ->title('Product Pulse')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
                Question::select('topic', 'Topic')->options(['speed' => 'Speed', 'ux' => 'UX']),
            ])
    );

    SimpleSurveys::register(
        Survey::make('dismissed-pulse')
            ->title('Dismissed Pulse')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    app()->setLocale('fr');
    $this->actingAs($alice)->postJson(route('simple-surveys.impression', 'product-pulse'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.open', 'product-pulse'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.responses.store', 'product-pulse'), [
        'answers' => ['score' => 5, 'topic' => 'speed'],
        'url' => 'https://app.example.com/account/alice-secret',
        'duration_ms' => 4200,
    ])->assertCreated();
    app()->setLocale('en');

    // Add a custom metadata key on Alice's response to verify non-allowlisted keys are also scrubbed
    $aliceResponse = SurveyResponse::query()->forRespondent($alice)->firstOrFail();
    $aliceResponse->update([
        'metadata' => array_merge($aliceResponse->metadata ?? [], ['ip_address' => '192.0.2.1']),
    ]);

    // Alice also opened and dismissed a second survey
    $this->actingAs($alice)->postJson(route('simple-surveys.impression', 'dismissed-pulse'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.open', 'dismissed-pulse'))->assertOk();
    $this->actingAs($alice)->postJson(route('simple-surveys.dismiss', 'dismissed-pulse'))->assertOk();

    // Bob abandoned product-pulse after opening
    $this->actingAs($bob)->postJson(route('simple-surveys.impression', 'product-pulse'))->assertOk();
    $this->actingAs($bob)->postJson(route('simple-surveys.open', 'product-pulse'))->assertOk();

    // 1 response + 1 dismissal + 2 opens + 2 impressions = 6 updated rows
    $updated = SimpleSurveys::anonymizeRespondent($alice);

    expect($updated)->toBe(6)
        ->and(SurveyResponse::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyDismissal::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyOpen::query()->forRespondent($alice)->count())->toBe(0)
        ->and(SurveyImpression::query()->forRespondent($alice)->count())->toBe(0);

    $anonymizedResponse = $aliceResponse->fresh();

    expect($anonymizedResponse)->not->toBeNull()
        ->and($anonymizedResponse?->respondent_type)->toStartWith('anonymous:')
        ->and((int) $anonymizedResponse?->respondent_id)->toBe(0)
        ->and($anonymizedResponse?->metadata)->toEqual([
            'duration_ms' => 4200,
            'locale' => 'fr',
        ]);

    // Aggregate metrics, answers, locales, and abandoned counts remain intact
    $results = SimpleSurveys::results('product-pulse');

    expect($results)->not->toBeNull()
        ->and($results['impressions_count'])->toBe(2)
        ->and($results['opens_count'])->toBe(2)
        ->and($results['responses_count'])->toBe(1)
        ->and($results['abandoned_count'])->toBe(1)
        ->and($results['response_rate'])->toBe(50.0)
        ->and($results['completion_rate'])->toBe(50.0)
        ->and($results['locales'])->toBe([
            ['locale' => 'fr', 'count' => 1, 'percentage' => 100.0],
        ])
        ->and($results['questions'][0]['stats'])->toBe(['avg' => 5.0, 'min' => 5.0, 'max' => 5.0]);

    // CSV export contains no leaked PII URL or tracking email/plan
    $stream = SimpleSurveys::exportCsv('product-pulse');
    expect($stream)->not->toBeNull();
    ob_start();
    $stream?->sendContent();
    $csv = (string) ob_get_clean();

    expect($csv)
        ->toContain('anonymous:')
        ->toContain('4200,fr')
        ->not->toContain('alice-secret')
        ->not->toContain('alice@example.com');
});

it('sets response metadata to null when only PII keys remain after anonymization', function (): void {
    $user = User::create(['name' => 'Pat', 'email' => 'pat@example.com']);

    SimpleSurveys::resolveTrackingContext(static fn (): array => ['account_id' => 99]);

    SimpleSurveys::register(
        Survey::make('pii-only-meta')
            ->questions([
                Question::rating('score', 'Score')->required(),
            ])
    );

    $record = SimpleSurveys::sync()->firstOrFail();

    $response = SurveyResponse::query()->create([
        'survey_id' => $record->id,
        'respondent_type' => $user->getMorphClass(),
        'respondent_id' => $user->getKey(),
        'metadata' => [
            'url' => '/billing',
            'tracking' => ['account_id' => 99],
            'custom_ip' => '10.0.0.1',
        ],
    ]);

    expect(SimpleSurveys::anonymizeRespondent($user))->toBe(1)
        ->and($response->fresh()?->metadata)->toBeNull();
});

it('anonymizes multiple respondents on the same survey without unique constraint collisions', function (): void {
    $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);

    SimpleSurveys::register(
        Survey::make('shared-survey')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    SimpleSurveys::register(
        Survey::make('shared-dismissed')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    foreach ([$alice, $bob] as $index => $user) {
        $this->actingAs($user)->postJson(route('simple-surveys.impression', 'shared-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.open', 'shared-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.responses.store', 'shared-survey'), [
            'answers' => ['score' => $index === 0 ? 5 : 3],
        ])->assertCreated();

        $this->actingAs($user)->postJson(route('simple-surveys.impression', 'shared-dismissed'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.open', 'shared-dismissed'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.dismiss', 'shared-dismissed'))->assertOk();
    }

    expect(SimpleSurveys::anonymizeRespondent($alice))->toBe(6)
        ->and(SimpleSurveys::anonymizeRespondent($bob))->toBe(6);

    $responses = SurveyResponse::query()->forSurvey('shared-survey')->get();
    $dismissals = SurveyDismissal::query()->forSurvey('shared-dismissed')->get();

    expect($responses)->toHaveCount(2)
        ->and($responses->pluck('respondent_type')->unique())->toHaveCount(2)
        ->and($dismissals)->toHaveCount(2)
        ->and($dismissals->pluck('respondent_type')->unique())->toHaveCount(2);

    $results = SimpleSurveys::results('shared-survey');
    expect($results)->not->toBeNull()
        ->and($results['responses_count'])->toBe(2)
        ->and($results['abandoned_count'])->toBe(0)
        ->and($results['questions'][0]['stats'])->toBe(['avg' => 4.0, 'min' => 3.0, 'max' => 5.0]);
});

it('supports forget and anonymize with uuid respondent_key_type', function (): void {
    $migration = require __DIR__.'/../../database/migrations/create_simple_surveys_tables.php.stub';
    $migration->down();
    config()->set('simple-surveys.respondent_key_type', 'uuid');
    $migration->up();

    Schema::create('uuid_users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamps();
    });

    $alice = UuidUser::create(['name' => 'Alice UUID', 'email' => 'alice-uuid@example.com']);
    $bob = UuidUser::create(['name' => 'Bob UUID', 'email' => 'bob-uuid@example.com']);
    $carol = UuidUser::create(['name' => 'Carol UUID', 'email' => 'carol-uuid@example.com']);

    SimpleSurveys::register(
        Survey::make('uuid-survey')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    foreach ([$alice, $bob, $carol] as $user) {
        $this->actingAs($user)->postJson(route('simple-surveys.impression', 'uuid-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.open', 'uuid-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.responses.store', 'uuid-survey'), [
            'answers' => ['score' => 5],
            'url' => '/uuid-page',
            'duration_ms' => 1500,
        ])->assertCreated();
    }

    expect($alice->anonymizeSurveyData())->toBe(3)
        ->and($bob->anonymizeSurveyData())->toBe(3)
        ->and($carol->forgetSurveyData())->toBe(3);

    $anonymizedRows = SurveyResponse::query()->forSurvey('uuid-survey')->get();

    expect($anonymizedRows)->toHaveCount(2)
        ->and($anonymizedRows->pluck('respondent_type')->unique())->toHaveCount(2)
        ->and($anonymizedRows->every(
            static fn (SurveyResponse $row): bool => str_starts_with($row->respondent_type, 'anonymous:')
                && $row->respondent_id === '00000000-0000-0000-0000-000000000000'
                && is_array($row->metadata)
                && count($row->metadata) === 2
                && ($row->metadata['duration_ms'] ?? null) === 1500
                && ($row->metadata['locale'] ?? null) === 'en'
        ))->toBeTrue()
        ->and(SurveyAnswer::query()->count())->toBe(2)
        ->and(SurveyImpression::query()->forSurvey('uuid-survey')->count())->toBe(2)
        ->and(SurveyOpen::query()->forSurvey('uuid-survey')->count())->toBe(2);
});

it('supports forget and anonymize with ulid respondent_key_type', function (): void {
    $migration = require __DIR__.'/../../database/migrations/create_simple_surveys_tables.php.stub';
    $migration->down();
    config()->set('simple-surveys.respondent_key_type', 'ulid');
    $migration->up();

    Schema::create('ulid_users', function (Blueprint $table): void {
        $table->ulid('id')->primary();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamps();
    });

    $alice = UlidUser::create(['name' => 'Alice ULID', 'email' => 'alice-ulid@example.com']);
    $bob = UlidUser::create(['name' => 'Bob ULID', 'email' => 'bob-ulid@example.com']);
    $carol = UlidUser::create(['name' => 'Carol ULID', 'email' => 'carol-ulid@example.com']);

    SimpleSurveys::register(
        Survey::make('ulid-survey')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    foreach ([$alice, $bob, $carol] as $user) {
        $this->actingAs($user)->postJson(route('simple-surveys.impression', 'ulid-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.open', 'ulid-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.responses.store', 'ulid-survey'), [
            'answers' => ['score' => 4],
            'url' => '/ulid-page',
            'duration_ms' => 2100,
        ])->assertCreated();
    }

    expect($alice->anonymizeSurveyData())->toBe(3)
        ->and($bob->anonymizeSurveyData())->toBe(3)
        ->and($carol->forgetSurveyData())->toBe(3);

    $anonymizedRows = SurveyResponse::query()->forSurvey('ulid-survey')->get();

    expect($anonymizedRows)->toHaveCount(2)
        ->and($anonymizedRows->pluck('respondent_type')->unique())->toHaveCount(2)
        ->and($anonymizedRows->every(
            static fn (SurveyResponse $row): bool => str_starts_with($row->respondent_type, 'anonymous:')
                && $row->respondent_id === '00000000000000000000000000'
                && is_array($row->metadata)
                && count($row->metadata) === 2
                && ($row->metadata['duration_ms'] ?? null) === 2100
                && ($row->metadata['locale'] ?? null) === 'en'
        ))->toBeTrue()
        ->and(SurveyAnswer::query()->count())->toBe(2)
        ->and(SurveyImpression::query()->forSurvey('ulid-survey')->count())->toBe(2)
        ->and(SurveyOpen::query()->forSurvey('ulid-survey')->count())->toBe(2);
});

it('provides HasSurveyResponses relationship and opt-in helpers without implicit deleting hooks', function (): void {
    $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);

    SimpleSurveys::register(
        Survey::make('trait-survey')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    foreach ([$alice, $bob] as $user) {
        $this->actingAs($user)->postJson(route('simple-surveys.impression', 'trait-survey'))->assertOk();
        $this->actingAs($user)->postJson(route('simple-surveys.responses.store', 'trait-survey'), [
            'answers' => ['score' => 5],
        ])->assertCreated();
    }

    expect($alice->surveyResponses)->toHaveCount(1)
        ->and($alice->surveyResponses()->count())->toBe(1);

    // Deleting a model does not silently delete or anonymize survey rows unless explicitly invoked
    $alice->delete();
    expect(SurveyResponse::query()->forRespondent($alice)->count())->toBe(1);

    expect($alice->forgetSurveyData())->toBe(2)
        ->and(SurveyResponse::query()->forRespondent($alice)->count())->toBe(0)
        ->and($bob->anonymizeSurveyData())->toBe(2)
        ->and(SurveyResponse::query()->forRespondent($bob)->count())->toBe(0)
        ->and(SurveyResponse::query()->forSurvey('trait-survey')->count())->toBe(1);
});
