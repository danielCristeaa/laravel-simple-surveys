<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use DanielCristea\SimpleSurveys\Events\SurveySubmitted;
use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Models\SurveyAnswer;
use DanielCristea\SimpleSurveys\Models\SurveyDismissal;
use DanielCristea\SimpleSurveys\Models\SurveyResponse;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\Tests\Support\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Event;

it('auto-syncs, persists relational answers, and dispatches event on submission', function (): void {
    Event::fake([SurveySubmitted::class]);

    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'plan' => 'pro']);

    SimpleSurveys::register(
        Survey::make('onboarding')
            ->thankYouMessage('Thanks for helping us improve!')
            ->target(fn (Builder $q) => $q->where('plan', 'pro'))
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
                Question::checkbox('features', 'Features')->options(['api' => 'API', 'ui' => 'UI']),
                Question::boolean('recommend', 'Recommend')->required(),
                Question::text('feedback', 'Feedback')->maxLength(255),
            ])
    );

    $response = $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'onboarding'), [
            'answers' => [
                'score' => 5,
                'features' => ['api', 'ui'],
                'recommend' => true,
                'feedback' => 'Loving it!',
            ],
            'url' => '/dashboard',
        ]);

    $response->assertCreated()
        ->assertJson([
            'message' => 'Thanks for helping us improve!',
            'survey_key' => 'onboarding',
        ]);

    $stored = SurveyResponse::query()
        ->forSurvey('onboarding')
        ->forRespondent($user)
        ->with('answers.question')
        ->first();

    expect($stored)->not->toBeNull()
        ->and($stored?->metadata)->toBe(['url' => '/dashboard', 'locale' => 'en'])
        ->and($stored?->created_at)->not->toBeNull()
        ->and(SurveyAnswer::query()->count())->toBe(4)
        ->and($stored?->answerFor('score'))->toBe(5)
        ->and($stored?->answerFor('features'))->toBe(['api', 'ui'])
        ->and($stored?->answerFor('recommend'))->toBeTrue()
        ->and($stored?->answerFor('feedback'))->toBe('Loving it!');

    Event::assertDispatched(SurveySubmitted::class, function (SurveySubmitted $event) use ($user): bool {
        return $event->survey->key() === 'onboarding'
            && $event->respondent->is($user)
            && $event->response->answers->count() === 4;
    });
});

it('returns 422 validation errors when answers are invalid', function (): void {
    $user = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);

    SimpleSurveys::register(
        Survey::make('quick-poll')->questions([
            Question::rating('score', 'Overall Score')->scale(1, 5)->required(),
        ])
    );

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'quick-poll'), [
            'answers' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['answers.score']);
});

it('rejects unauthenticated, unknown, inactive, ineligible, and duplicate submissions', function (): void {
    $freeUser = User::create(['name' => 'Free', 'email' => 'free@example.com', 'plan' => 'free']);
    $proUser = User::create(['name' => 'Pro', 'email' => 'pro@example.com', 'plan' => 'pro']);

    SimpleSurveys::register(Survey::make('closed-one')->closed()->questions([Question::text('q', 'Q')]));
    SimpleSurveys::register(
        Survey::make('pro-only')
            ->target(fn (Builder $q) => $q->where('plan', 'pro'))
            ->questions([Question::text('q', 'Q')])
    );

    // Unauthenticated
    $this->postJson(route('simple-surveys.responses.store', 'pro-only'), ['answers' => ['q' => 'hi']])
        ->assertUnauthorized();

    // Unknown survey
    $this->actingAs($proUser)
        ->postJson(route('simple-surveys.responses.store', 'missing'), ['answers' => []])
        ->assertNotFound();

    // Closed survey
    $this->actingAs($proUser)
        ->postJson(route('simple-surveys.responses.store', 'closed-one'), ['answers' => ['q' => 'hi']])
        ->assertForbidden();

    // Ineligible user
    $this->actingAs($freeUser)
        ->postJson(route('simple-surveys.responses.store', 'pro-only'), ['answers' => ['q' => 'hi']])
        ->assertForbidden();

    // First valid submission
    $this->actingAs($proUser)
        ->postJson(route('simple-surveys.responses.store', 'pro-only'), ['answers' => ['q' => 'hi']])
        ->assertCreated();

    // Duplicate submission
    $this->actingAs($proUser)
        ->postJson(route('simple-surveys.responses.store', 'pro-only'), ['answers' => ['q' => 'again']])
        ->assertConflict();
});

it('allows submission after dismissal cooldown expires and removes the dismissal row', function (): void {
    $user = User::create(['name' => 'Liam', 'email' => 'liam@example.com']);

    SimpleSurveys::register(
        Survey::make('reprompt-submit')
            ->repromptAfterDays(7)
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    // User dismisses first
    $this->actingAs($user)
        ->postJson(route('simple-surveys.dismiss', 'reprompt-submit'))
        ->assertOk();

    expect(SurveyDismissal::query()->forSurvey('reprompt-submit')->forRespondent($user)->count())->toBe(1);

    // Still within cooldown -> submission blocked with 409
    $this->travel(3)->days();

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'reprompt-submit'), [
            'answers' => ['score' => 5],
        ])
        ->assertConflict();

    // Cooldown expires -> submission succeeds and deletes the stale dismissal
    $this->travel(5)->days();

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'reprompt-submit'), [
            'answers' => ['score' => 5],
        ])
        ->assertCreated();

    expect(SurveyDismissal::query()->forSurvey('reprompt-submit')->forRespondent($user)->count())->toBe(0)
        ->and(SurveyResponse::query()->forSurvey('reprompt-submit')->forRespondent($user)->count())->toBe(1)
        ->and(SimpleSurveys::isEligible('reprompt-submit', $user))->toBeFalse();
});

it('handles conditional follow-up questions end-to-end on submission', function (): void {
    $happyUser = User::create(['name' => 'Happy', 'email' => 'happy@example.com']);
    $unhappyUser = User::create(['name' => 'Unhappy', 'email' => 'unhappy@example.com']);

    SimpleSurveys::register(
        Survey::make('csat-conditional')->questions([
            Question::rating('score', 'How was your experience?')->scale(1, 5)->required(),
            Question::textarea('low_reason', 'What could we improve?')
                ->when('score', '<=', 3)
                ->required(),
        ])
    );

    // High score skips required follow-up and discards any stale hidden text
    $this->actingAs($happyUser)
        ->postJson(route('simple-surveys.responses.store', 'csat-conditional'), [
            'answers' => [
                'score' => 5,
                'low_reason' => 'Leftover text from earlier click',
            ],
        ])
        ->assertCreated();

    $happyResponse = SurveyResponse::query()
        ->forSurvey('csat-conditional')
        ->forRespondent($happyUser)
        ->with('answers.question')
        ->firstOrFail();

    expect($happyResponse->answerFor('score'))->toBe(5)
        ->and($happyResponse->answerFor('low_reason'))->toBeNull();

    // Low score enforces required follow-up
    $this->actingAs($unhappyUser)
        ->postJson(route('simple-surveys.responses.store', 'csat-conditional'), [
            'answers' => [
                'score' => 2,
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['answers.low_reason']);

    // Low score with follow-up filled succeeds and persists both answers
    $this->actingAs($unhappyUser)
        ->postJson(route('simple-surveys.responses.store', 'csat-conditional'), [
            'answers' => [
                'score' => 2,
                'low_reason' => 'Checkout took too long',
            ],
        ])
        ->assertCreated();

    $unhappyResponse = SurveyResponse::query()
        ->forSurvey('csat-conditional')
        ->forRespondent($unhappyUser)
        ->with('answers.question')
        ->firstOrFail();

    expect($unhappyResponse->answerFor('score'))->toBe(2)
        ->and($unhappyResponse->answerFor('low_reason'))->toBe('Checkout took too long');
});

it('rejects submissions once a synced survey passes ends_at and accepts them once starts_at passes', function (): void {
    $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com']);
    $baseTime = CarbonImmutable::parse('2026-11-27 12:00:00');
    $this->travelTo($baseTime);

    SimpleSurveys::register(
        Survey::make('expiring-survey')
            ->until($baseTime->addHour())
            ->questions([Question::text('q', 'Q')->required()])
    );

    SimpleSurveys::register(
        Survey::make('future-survey')
            ->startsAt($baseTime->addHours(2))
            ->questions([Question::text('q', 'Q')->required()])
    );

    SimpleSurveys::sync();

    // Before ends_at: Alice can submit expiring-survey; future-survey is rejected with 403
    $this->actingAs($alice)
        ->postJson(route('simple-surveys.responses.store', 'expiring-survey'), [
            'answers' => ['q' => 'Before expiry'],
        ])
        ->assertCreated();

    $this->actingAs($alice)
        ->postJson(route('simple-surveys.responses.store', 'future-survey'), [
            'answers' => ['q' => 'Too early'],
        ])
        ->assertForbidden();

    // Advance past expiring-survey's ends_at AND future-survey's starts_at without re-syncing
    $this->travelTo($baseTime->addHours(3));

    $this->actingAs($bob)
        ->postJson(route('simple-surveys.responses.store', 'expiring-survey'), [
            'answers' => ['q' => 'After expiry'],
        ])
        ->assertForbidden();

    $this->actingAs($bob)
        ->postJson(route('simple-surveys.responses.store', 'future-survey'), [
            'answers' => ['q' => 'Now active!'],
        ])
        ->assertCreated();
});

it('accepts submissions on a reopened survey even when its code ends_at is in the past', function (): void {
    $user = User::create(['name' => 'ReopenedUser', 'email' => 'reopened@example.com']);
    $baseTime = CarbonImmutable::parse('2026-11-27 12:00:00');
    $this->travelTo($baseTime);

    SimpleSurveys::register(
        Survey::make('past-end-survey')
            ->until($baseTime->subDay())
            ->questions([Question::text('q', 'Q')->required()])
    );

    SimpleSurveys::sync();

    // Expired survey rejects submission
    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'past-end-survey'), [
            'answers' => ['q' => 'Before reopen'],
        ])
        ->assertForbidden();

    // Admin reopens -> user sees impression, opens, and submits (all calling synchronizer->sync)
    SimpleSurveys::reopen('past-end-survey');

    $this->actingAs($user)
        ->postJson(route('simple-surveys.impression', 'past-end-survey'))
        ->assertOk();

    $this->actingAs($user)
        ->postJson(route('simple-surveys.open', 'past-end-survey'))
        ->assertOk();

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'past-end-survey'), [
            'answers' => ['q' => 'Submitted after reopen'],
        ])
        ->assertCreated();
});

it('does not persist all-null answer rows for unanswered or hidden questions', function (): void {
    $user = User::create(['name' => 'Sparse User', 'email' => 'sparse@example.com']);

    SimpleSurveys::register(
        Survey::make('sparse-answers-survey')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
                Question::textarea('low_reason', 'Why?')->when('score', '<=', 2),
                Question::text('optional_note', 'Optional note'),
                Question::checkbox('tags', 'Tags')->options(['a' => 'A', 'b' => 'B']),
            ])
    );

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'sparse-answers-survey'), [
            'answers' => [
                'score' => 5,
                'low_reason' => 'Stale hidden value',
                'optional_note' => '',
                'tags' => [],
            ],
        ])
        ->assertCreated();

    $response = SurveyResponse::query()
        ->forSurvey('sparse-answers-survey')
        ->forRespondent($user)
        ->with('answers.question')
        ->firstOrFail();

    expect($response->answers)->toHaveCount(1)
        ->and($response->answerFor('score'))->toBe(5)
        ->and($response->answerFor('low_reason'))->toBeNull()
        ->and($response->answerFor('optional_note'))->toBeNull()
        ->and($response->answerFor('tags'))->toBeNull();
});
