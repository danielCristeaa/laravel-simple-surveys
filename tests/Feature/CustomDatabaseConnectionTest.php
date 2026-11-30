<?php

declare(strict_types=1);

use DanielCristea\SimpleSurveys\Enums\SurveyStatus;
use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Models\SurveyAnswer;
use DanielCristea\SimpleSurveys\Models\SurveyDismissal;
use DanielCristea\SimpleSurveys\Models\SurveyImpression;
use DanielCristea\SimpleSurveys\Models\SurveyOpen;
use DanielCristea\SimpleSurveys\Models\SurveyQuestion;
use DanielCristea\SimpleSurveys\Models\SurveyRecord;
use DanielCristea\SimpleSurveys\Models\SurveyResponse;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Services\SurveyEligibilityResolver;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\Tests\Support\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @return array<int, string>
 */
function simpleSurveysTables(): array
{
    return [
        'simple_surveys',
        'simple_survey_questions',
        'simple_survey_responses',
        'simple_survey_answers',
        'simple_survey_dismissals',
        'simple_survey_opens',
        'simple_survey_impressions',
    ];
}

function configureSecondaryConnection(): void
{
    // Drop package tables from the default connection so any stray query targeting
    // the default connection fails immediately instead of silently succeeding.
    config()->set('simple-surveys.connection', null);
    $migration = require __DIR__.'/../../database/migrations/create_simple_surveys_tables.php.stub';
    $migration->down();

    config()->set('database.connections.surveys_secondary', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);

    DB::purge('surveys_secondary');
    config()->set('simple-surveys.connection', 'surveys_secondary');

    $migration = require __DIR__.'/../../database/migrations/create_simple_surveys_tables.php.stub';
    $migration->up();
}

afterEach(function (): void {
    config()->set('simple-surveys.connection', null);
    DB::purge('surveys_secondary');
});

it('keeps default null connection behavior unchanged across models, migrations, and lifecycle', function (): void {
    expect(config('simple-surveys.connection'))->toBeNull();

    foreach ([
        new SurveyRecord,
        new SurveyQuestion,
        new SurveyResponse,
        new SurveyAnswer,
        new SurveyDismissal,
        new SurveyOpen,
        new SurveyImpression,
    ] as $model) {
        expect($model->getConnectionName())->toBeNull();
    }

    $user = User::create(['name' => 'Default User', 'email' => 'default@example.com', 'plan' => 'pro']);

    SimpleSurveys::register(
        Survey::make('default-conn-survey')
            ->title('Default Connection Survey')
            ->target(static fn (Builder $query): Builder => $query->where('plan', 'pro'))
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
            ])
    );

    SimpleSurveys::sync();

    expect(SimpleSurveys::forUser($user)?->key())->toBe('default-conn-survey');

    $this->actingAs($user)->postJson(route('simple-surveys.impression', 'default-conn-survey'))->assertOk();
    $this->actingAs($user)->postJson(route('simple-surveys.open', 'default-conn-survey'))->assertOk();
    $this->actingAs($user)->postJson(route('simple-surveys.responses.store', 'default-conn-survey'), [
        'answers' => ['score' => 5],
    ])->assertCreated();

    expect(DB::connection('testing')->table('simple_surveys')->count())->toBe(1)
        ->and(DB::connection('testing')->table('simple_survey_responses')->count())->toBe(1);

    // Empty string connection falls back to parent/default connection as well.
    config()->set('simple-surveys.connection', '');
    expect((new SurveyRecord)->getConnectionName())->toBeNull();
});

it('runs full end-to-end survey lifecycle on a configured secondary database connection while keeping users on default', function (): void {
    configureSecondaryConnection();

    foreach (simpleSurveysTables() as $table) {
        expect(Schema::connection('testing')->hasTable($table))->toBeFalse()
            ->and(Schema::connection('surveys_secondary')->hasTable($table))->toBeTrue();
    }

    expect(Schema::connection('testing')->hasTable('users'))->toBeTrue()
        ->and(Schema::connection('surveys_secondary')->hasTable('users'))->toBeFalse();

    foreach ([
        new SurveyRecord,
        new SurveyQuestion,
        new SurveyResponse,
        new SurveyAnswer,
        new SurveyDismissal,
        new SurveyOpen,
        new SurveyImpression,
    ] as $model) {
        expect($model->getConnectionName())->toBe('surveys_secondary');
    }

    // Users live strictly on the default ('testing') connection.
    $proUser = User::create(['name' => 'Pro User', 'email' => 'pro@example.com', 'plan' => 'pro']);
    $dismissUser = User::create(['name' => 'Dismiss User', 'email' => 'dismiss@example.com', 'plan' => 'pro']);
    $abandonedUser = User::create(['name' => 'Abandoned User', 'email' => 'abandoned@example.com', 'plan' => 'pro']);
    $freeUser = User::create(['name' => 'Free User', 'email' => 'free@example.com', 'plan' => 'free']);

    $survey = Survey::make('secondary-db-nps')
        ->title('Secondary DB NPS')
        ->description('Runs entirely on surveys_secondary')
        ->target(static fn (Builder $query): Builder => $query->where('plan', 'pro'))
        ->questions([
            Question::rating('score', 'Overall score')->scale(1, 5)->required(),
            Question::text('feedback', 'Feedback'),
        ]);

    SimpleSurveys::register($survey);

    // 1. Sync runs against surveys_secondary.
    $synced = SimpleSurveys::sync();
    expect($synced)->toHaveCount(1)
        ->and(DB::connection('surveys_secondary')->table('simple_surveys')->count())->toBe(1)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_questions')->count())->toBe(2);

    // 2. Eligibility checks surveys_secondary for exclusions and default connection for ->target().
    $resolver = app(SurveyEligibilityResolver::class);
    expect($resolver->isEligible($survey, $proUser))->toBeTrue()
        ->and($resolver->isEligible($survey, $freeUser))->toBeFalse()
        ->and(SimpleSurveys::forUser($proUser)?->key())->toBe('secondary-db-nps')
        ->and(SimpleSurveys::forUser($freeUser))->toBeNull();

    // 3. Impression, open, and submission transactions run on surveys_secondary.
    $this->actingAs($proUser)->postJson(route('simple-surveys.impression', 'secondary-db-nps'))->assertOk();
    $this->actingAs($proUser)->postJson(route('simple-surveys.open', 'secondary-db-nps'))->assertOk();
    $this->actingAs($proUser)->postJson(route('simple-surveys.responses.store', 'secondary-db-nps'), [
        'answers' => [
            'score' => 5,
            'feedback' => 'Isolated analytics DB works!',
        ],
        'url' => '/billing',
    ])->assertCreated();

    // Verify respondent relation still resolves from the host User's default connection.
    $storedResponse = SurveyResponse::query()->forSurvey('secondary-db-nps')->forRespondent($proUser)->firstOrFail();
    $freshResponse = $storedResponse->fresh(['answers.question', 'respondent', 'survey']);

    expect($freshResponse)->not->toBeNull()
        ->and($freshResponse?->respondent?->is($proUser))->toBeTrue()
        ->and($storedResponse->respondent?->is($proUser))->toBeTrue()
        ->and($freshResponse?->answerFor('score'))->toBe(5)
        ->and($freshResponse?->answerFor('feedback'))->toBe('Isolated analytics DB works!');

    // Abandoned open user.
    $this->actingAs($abandonedUser)->postJson(route('simple-surveys.impression', 'secondary-db-nps'))->assertOk();
    $this->actingAs($abandonedUser)->postJson(route('simple-surveys.open', 'secondary-db-nps'))->assertOk();

    // Dismissal transaction on surveys_secondary.
    $this->actingAs($dismissUser)->postJson(route('simple-surveys.impression', 'secondary-db-nps'))->assertOk();
    $this->actingAs($dismissUser)->postJson(route('simple-surveys.dismiss', 'secondary-db-nps'))->assertOk();

    // After submission / dismissal, users are excluded via surveys_secondary queries.
    expect($resolver->isEligible($survey, $proUser))->toBeFalse()
        ->and($resolver->isEligible($survey, $dismissUser))->toBeFalse()
        ->and($resolver->isEligible($survey, $abandonedUser))->toBeTrue();

    expect(DB::connection('surveys_secondary')->table('simple_survey_impressions')->count())->toBe(3)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_opens')->count())->toBe(2)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_responses')->count())->toBe(1)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_answers')->count())->toBe(2)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_dismissals')->count())->toBe(1);

    // 4. Summaries & detailed results read from surveys_secondary.
    $summaries = SimpleSurveys::summaries()->keyBy('key');
    expect($summaries['secondary-db-nps']['impressions_count'])->toBe(3)
        ->and($summaries['secondary-db-nps']['opens_count'])->toBe(2)
        ->and($summaries['secondary-db-nps']['abandoned_count'])->toBe(1)
        ->and($summaries['secondary-db-nps']['responses_count'])->toBe(1)
        ->and($summaries['secondary-db-nps']['dismissals_count'])->toBe(1);

    $results = SimpleSurveys::results('secondary-db-nps');
    expect($results)->not->toBeNull()
        ->and($results['responses_count'])->toBe(1)
        ->and($results['questions'][0]['stats']['avg'])->toBe(5.0)
        ->and($results['questions'][1]['recent_answers'][0]['value'])->toBe('Isolated analytics DB works!');

    // 5. CSV export reads from surveys_secondary.
    $stream = SimpleSurveys::exportCsv('secondary-db-nps', 'secondary-export.csv');
    expect($stream)->toBeInstanceOf(StreamedResponse::class);

    ob_start();
    $stream->sendContent();
    $csv = (string) ob_get_clean();

    expect($csv)
        ->toContain('/billing,5,"Isolated analytics DB works!"');

    // 6. Lifecycle close(), reopen(), and reset() execute against surveys_secondary.
    $closed = SimpleSurveys::close('secondary-db-nps');
    expect($closed?->status)->toBe(SurveyStatus::Closed)
        ->and($resolver->isEligible($survey, $abandonedUser))->toBeFalse();

    $reopened = SimpleSurveys::reopen('secondary-db-nps');
    expect($reopened?->status)->toBe(SurveyStatus::Active)
        ->and($resolver->isEligible($survey, $abandonedUser))->toBeTrue();

    expect(SimpleSurveys::reset('secondary-db-nps'))->toBeTrue()
        ->and(DB::connection('surveys_secondary')->table('simple_survey_responses')->count())->toBe(0)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_answers')->count())->toBe(0)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_dismissals')->count())->toBe(0)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_opens')->count())->toBe(0)
        ->and(DB::connection('surveys_secondary')->table('simple_survey_impressions')->count())->toBe(0);

    // 7. Migration down() drops tables only from surveys_secondary while keeping users on testing.
    $migration = require __DIR__.'/../../database/migrations/create_simple_surveys_tables.php.stub';
    $migration->down();

    foreach (simpleSurveysTables() as $table) {
        expect(Schema::connection('surveys_secondary')->hasTable($table))->toBeFalse();
    }

    expect(Schema::connection('testing')->hasTable('users'))->toBeTrue();
});
