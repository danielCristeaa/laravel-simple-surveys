<?php

declare(strict_types=1);

use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Models\SurveyRecord;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Services\SurveyTranslator;
use DanielCristea\SimpleSurveys\Services\WidgetStyles;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\Tests\Support\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

it('persists scale labels in database constraints on sync and clears them when removed', function (): void {
    SimpleSurveys::register(
        Survey::make('nps-sync')
            ->title('NPS Sync')
            ->questions([
                Question::nps('nps', 'How likely are you to recommend us?')->required(),
                Question::rating('csat', 'Satisfaction')->scale(1, 5)->scaleLabels('Poor', 'Great'),
                Question::rating('plain', 'Plain rating')->scale(1, 5),
            ])
    );

    SimpleSurveys::sync();

    $record = SurveyRecord::query()->byKey('nps-sync')->with('questions')->firstOrFail();
    $questions = $record->questions->keyBy('key');

    expect($questions->get('nps')?->constraints)->toEqual([
        'min' => 0,
        'max' => 10,
        'min_label' => 'Not at all likely',
        'max_label' => 'Extremely likely',
    ])->and($questions->get('csat')?->constraints)->toEqual([
        'min' => 1,
        'max' => 5,
        'min_label' => 'Poor',
        'max_label' => 'Great',
    ])->and($questions->get('plain')?->constraints)->toEqual([
        'min' => 1,
        'max' => 5,
    ]);

    // Removing scaleLabels() clears min_label and max_label from constraints on re-sync
    SimpleSurveys::clear();
    SimpleSurveys::register(
        Survey::make('nps-sync')
            ->title('NPS Sync')
            ->questions([
                Question::nps('nps', 'How likely are you to recommend us?')
                    ->scaleLabels(null, null)
                    ->required(),
            ])
    );

    SimpleSurveys::sync();

    $updatedQuestion = SurveyRecord::query()
        ->byKey('nps-sync')
        ->firstOrFail()
        ->questions()
        ->where('key', 'nps')
        ->firstOrFail();

    expect($updatedQuestion->constraints)->toEqual([
        'min' => 0,
        'max' => 10,
    ]);
});

it('validates 0-10 submissions for Question::nps()', function (): void {
    $user = User::create(['name' => 'Alex', 'email' => 'alex@example.com']);

    SimpleSurveys::register(
        Survey::make('nps-validation')
            ->title('NPS Validation')
            ->questions([
                Question::nps('nps', 'How likely are you to recommend us?')->required(),
            ])
    );

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'nps-validation'), [
            'answers' => ['nps' => 11],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['answers.nps']);

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'nps-validation'), [
            'answers' => ['nps' => -1],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['answers.nps']);

    $this->actingAs($user)
        ->postJson(route('simple-surveys.responses.store', 'nps-validation'), [
            'answers' => ['nps' => 0],
        ])
        ->assertCreated();
});

it('exposes min_label and max_label in eligible json and translates them in active locale', function (): void {
    $tempLangPath = $this->useIsolatedLangPath();
    File::ensureDirectoryExists($tempLangPath.'/fr');
    File::put($tempLangPath.'/fr/simple-surveys.php', <<<'PHP'
<?php

return [
    'nps-api' => [
        'title' => 'Sondage NPS',
        'questions' => [
            'nps' => [
                'label' => 'Quelle est la probabilité que vous nous recommandiez ?',
                'min_label' => 'Pas du tout probable',
                'max_label' => 'Extrêmement probable',
            ],
        ],
    ],
];
PHP);
    app('translator')->setLoaded([]);

    $user = User::create(['name' => 'Claire', 'email' => 'claire@example.com']);

    SimpleSurveys::register(
        Survey::make('nps-api')
            ->title('NPS API')
            ->questions([
                Question::nps('nps', 'How likely are you to recommend us?')->required(),
                Question::rating('plain', 'Plain score')->scale(1, 5),
            ])
    );

    app()->setLocale('en');

    $this->actingAs($user)
        ->getJson(route('simple-surveys.eligible'))
        ->assertOk()
        ->assertJson([
            'survey' => [
                'key' => 'nps-api',
                'questions' => [
                    [
                        'key' => 'nps',
                        'type' => 'rating',
                        'min' => 0,
                        'max' => 10,
                        'min_label' => 'Not at all likely',
                        'max_label' => 'Extremely likely',
                    ],
                    [
                        'key' => 'plain',
                        'type' => 'rating',
                        'min' => 1,
                        'max' => 5,
                        'min_label' => null,
                        'max_label' => null,
                    ],
                ],
            ],
        ]);

    app()->setLocale('fr');

    $this->actingAs($user)
        ->getJson(route('simple-surveys.eligible'))
        ->assertOk()
        ->assertJson([
            'survey' => [
                'key' => 'nps-api',
                'title' => 'Sondage NPS',
                'questions' => [
                    [
                        'key' => 'nps',
                        'label' => 'Quelle est la probabilité que vous nous recommandiez ?',
                        'min' => 0,
                        'max' => 10,
                        'min_label' => 'Pas du tout probable',
                        'max_label' => 'Extrêmement probable',
                    ],
                    [
                        'key' => 'plain',
                        'min_label' => null,
                        'max_label' => null,
                    ],
                ],
            ],
        ]);

    app()->setLocale('en');
});

it('renders rating scale anchor labels in the widget with zero inline styles and omits wrapper when unset', function (): void {
    $user = User::create(['name' => 'Maya', 'email' => 'maya@example.com']);

    SimpleSurveys::register(
        Survey::make('nps-widget')
            ->title('NPS Widget')
            ->questions([
                Question::nps('nps', 'How likely are you to recommend us?')->required(),
            ])
    );

    $this->actingAs($user);

    $npsHtml = Blade::render('<x-simple-surveys::widget />');

    for ($score = 0; $score <= 10; $score++) {
        expect($npsHtml)->toContain('value="'.$score.'"');
    }

    expect($npsHtml)
        ->toContain('<div class="lss-rating-labels">')
        ->toContain('<span class="lss-rating-label-min">Not at all likely</span>')
        ->toContain('<span class="lss-rating-label-max">Extremely likely</span>')
        ->not->toMatch('/\sstyle\s*=\s*["\']/i');

    expect(WidgetStyles::css())
        ->toContain(':where(.lss-rating-labels)')
        ->toContain('justify-content: space-between')
        ->toContain('var(--_lss-muted)');

    // Partial label (max only) still renders labels container with empty min span
    SimpleSurveys::clear();
    SimpleSurveys::register(
        Survey::make('partial-widget')
            ->title('Partial Widget')
            ->questions([
                Question::rating('score', 'Rate')->scale(1, 5)->scaleLabels(null, 'Best'),
            ])
    );

    $partialHtml = Blade::render('<x-simple-surveys::widget />');

    expect($partialHtml)
        ->toContain('<div class="lss-rating-labels">')
        ->toContain('<span class="lss-rating-label-min"></span>')
        ->toContain('<span class="lss-rating-label-max">Best</span>');

    // Unlabeled rating omits .lss-rating-labels completely
    SimpleSurveys::clear();
    SimpleSurveys::register(
        Survey::make('unlabeled-widget')
            ->title('Unlabeled Widget')
            ->questions([
                Question::rating('score', 'Rate')->scale(1, 5),
            ])
    );

    $unlabeledHtml = Blade::render('<x-simple-surveys::widget />');

    expect($unlabeledHtml)
        ->not->toContain('<div class="lss-rating-labels">')
        ->not->toContain('class="lss-rating-label-min"')
        ->not->toContain('class="lss-rating-label-max"');
});

it('extracts, scaffolds, merges, and resolves rating scale label translations', function (): void {
    $tempLangPath = $this->useIsolatedLangPath();
    config()->set('simple-surveys.translations.locales', ['fr']);

    SimpleSurveys::register(
        Survey::make('nps-i18n')
            ->title('NPS Survey')
            ->questions([
                Question::nps('nps', 'How likely are you to recommend us?'),
                Question::rating('plain', 'Plain rating')->scale(1, 5),
            ])
    );

    $survey = SimpleSurveys::find('nps-i18n');
    expect($survey)->not->toBeNull();

    $translator = app(SurveyTranslator::class);
    $extracted = $translator->extract($survey);

    expect($extracted['questions']['nps'])->toBe([
        'label' => 'How likely are you to recommend us?',
        'min_label' => 'Not at all likely',
        'max_label' => 'Extremely likely',
    ])->and($extracted['questions']['plain'])->toBe([
        'label' => 'Plain rating',
    ]);

    $this->artisan('simple-surveys:translations')
        ->assertSuccessful();

    $enData = require $tempLangPath.'/en/simple-surveys.php';
    $frPath = $tempLangPath.'/fr/simple-surveys.php';
    $frData = require $frPath;

    expect($enData['nps-i18n']['questions']['nps']['min_label'])->toBe('Not at all likely')
        ->and($enData['nps-i18n']['questions']['nps']['max_label'])->toBe('Extremely likely')
        ->and($enData['nps-i18n']['questions']['plain'])->not->toHaveKey('min_label')
        ->and($frData['nps-i18n']['questions']['nps']['min_label'])->toBe('Not at all likely');

    File::put($frPath, <<<'PHP'
<?php

return [
    'nps-i18n' => [
        'title' => 'Sondage NPS',
        'questions' => [
            'nps' => [
                'label' => 'Nous recommanderiez-vous ?',
                'min_label' => 'Pas du tout probable',
                'max_label' => 'Extrêmement probable',
            ],
        ],
    ],
];
PHP);

    app('translator')->setLoaded([]);

    // Re-running command preserves French scale label translations while adding missing keys
    $this->artisan('simple-surveys:translations', ['--empty' => true])
        ->assertSuccessful();

    $frMerged = require $frPath;

    expect($frMerged['nps-i18n']['questions']['nps']['min_label'])->toBe('Pas du tout probable')
        ->and($frMerged['nps-i18n']['questions']['nps']['max_label'])->toBe('Extrêmement probable')
        ->and($frMerged['nps-i18n']['questions']['plain']['label'])->toBe('');

    $npsQuestion = $survey->getQuestions()[0];
    $plainQuestion = $survey->getQuestions()[1];

    expect($translator->questionMinLabel($survey, $npsQuestion, 'fr'))->toBe('Pas du tout probable')
        ->and($translator->questionMaxLabel($survey, $npsQuestion, 'fr'))->toBe('Extrêmement probable')
        ->and($translator->questionMinLabel($survey, $npsQuestion, 'fr_CA'))->toBe('Pas du tout probable')
        ->and($translator->questionMaxLabel($survey, $npsQuestion, 'de'))->toBe('Extremely likely')
        ->and($translator->questionMinLabel($survey, $plainQuestion, 'fr'))->toBeNull()
        ->and($translator->questionMaxLabel($survey, $plainQuestion, 'fr'))->toBeNull();
});
