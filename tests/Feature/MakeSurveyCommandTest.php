<?php

declare(strict_types=1);

use DanielCristea\SimpleSurveys\Contracts\SurveyDefinition;
use DanielCristea\SimpleSurveys\Enums\QuestionConditionOperator;
use DanielCristea\SimpleSurveys\Enums\QuestionType;
use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    File::deleteDirectory(app_path('Surveys'));
});

afterEach(function (): void {
    File::deleteDirectory(app_path('Surveys'));
});

it('scaffolds a SurveyDefinition class with derived kebab-case key and registration hint', function (): void {
    $path = app_path('Surveys/OnboardingFeedbackSurvey.php');

    $this->artisan('make:survey', ['name' => 'OnboardingFeedbackSurvey'])
        ->expectsOutputToContain('SimpleSurveys::register(App\Surveys\OnboardingFeedbackSurvey::class);')
        ->assertSuccessful();

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    expect($contents)
        ->toContain('declare(strict_types=1);')
        ->toContain('namespace App\Surveys;')
        ->toContain('final class OnboardingFeedbackSurvey implements SurveyDefinition')
        ->toContain("Survey::make('onboarding-feedback')");

    $lint = new Process([PHP_BINARY, '-l', $path]);
    $lint->run();
    expect($lint->isSuccessful())->toBeTrue();

    require_once $path;

    $fqcn = 'App\\Surveys\\OnboardingFeedbackSurvey';
    $definition = new $fqcn;
    expect($definition)->toBeInstanceOf(SurveyDefinition::class);

    $survey = $definition->definition();
    expect($survey)->toBeInstanceOf(Survey::class)
        ->and($survey->key())->toBe('onboarding-feedback')
        ->and($survey->getTitle())->toBe('Onboarding Feedback')
        ->and($survey->hasCustomBannerText())->toBeTrue();

    $rating = $survey->question('experience');
    $followUp = $survey->question('feedback');

    expect($rating)->not->toBeNull()
        ->and($rating?->type())->toBe(QuestionType::Rating)
        ->and($rating?->getMin())->toBe(1)
        ->and($rating?->getMax())->toBe(5)
        ->and($rating?->isRequired())->toBeTrue()
        ->and($followUp)->not->toBeNull()
        ->and($followUp?->type())->toBe(QuestionType::Textarea)
        ->and($followUp?->getConditions())->toHaveCount(1)
        ->and($followUp?->getConditions()[0]->questionKey)->toBe('experience')
        ->and($followUp?->getConditions()[0]->operator)->toBe(QuestionConditionOperator::LessThanOrEqual)
        ->and($followUp?->getConditions()[0]->value)->toBe(3);

    SimpleSurveys::register($fqcn);
    expect(SimpleSurveys::find('onboarding-feedback'))->not->toBeNull();
});

it('scaffolds nested namespaces and strips trailing Survey suffix for the key', function (): void {
    $path = app_path('Surveys/Billing/ChurnSurvey.php');

    $this->artisan('make:survey', ['name' => 'Billing/ChurnSurvey'])
        ->expectsOutputToContain('SimpleSurveys::register(App\Surveys\Billing\ChurnSurvey::class);')
        ->assertSuccessful();

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    expect($contents)
        ->toContain('namespace App\Surveys\Billing;')
        ->toContain('final class ChurnSurvey implements SurveyDefinition')
        ->toContain("Survey::make('churn')");

    require_once $path;

    $fqcn = 'App\\Surveys\\Billing\\ChurnSurvey';
    /** @var SurveyDefinition $definition */
    $definition = new $fqcn;

    expect($definition->definition()->key())->toBe('churn');
});

it('falls back to survey key when class basename is Survey', function (): void {
    $path = app_path('Surveys/Survey.php');

    $this->artisan('make:survey', ['name' => 'Survey'])
        ->expectsOutputToContain('SimpleSurveys::register(App\Surveys\Survey::class);')
        ->assertSuccessful();

    expect(File::exists($path))->toBeTrue();

    require_once $path;

    $fqcn = 'App\\Surveys\\Survey';
    /** @var SurveyDefinition $definition */
    $definition = new $fqcn;

    expect($definition->definition()->key())->toBe('survey');
});

it('overrides the derived key when --key is provided and rejects an empty --key', function (): void {
    $path = app_path('Surveys/PostPurchaseSurvey.php');

    $this->artisan('make:survey', [
        'name' => 'PostPurchaseSurvey',
        '--key' => 'custom-key',
    ])->assertSuccessful();

    expect(File::exists($path))->toBeTrue();
    expect(File::get($path))->toContain("Survey::make('custom-key')");

    require_once $path;

    $fqcn = 'App\\Surveys\\PostPurchaseSurvey';
    /** @var SurveyDefinition $definition */
    $definition = new $fqcn;

    expect($definition->definition()->key())->toBe('custom-key');

    $emptyKeyPath = app_path('Surveys/InvalidKeySurvey.php');

    $this->artisan('make:survey', [
        'name' => 'InvalidKeySurvey',
        '--key' => '   ',
    ])->assertFailed();

    expect(File::exists($emptyKeyPath))->toBeFalse();
});

it('scaffolds an NPS 0-10 template with conditional detractor follow-up when --nps is passed', function (): void {
    $path = app_path('Surveys/ProductNpsSurvey.php');

    $this->artisan('make:survey', [
        'name' => 'ProductNpsSurvey',
        '--nps' => true,
    ])
        ->expectsOutputToContain('SimpleSurveys::register(App\Surveys\ProductNpsSurvey::class);')
        ->assertSuccessful();

    expect(File::exists($path))->toBeTrue();

    $lint = new Process([PHP_BINARY, '-l', $path]);
    $lint->run();
    expect($lint->isSuccessful())->toBeTrue();

    require_once $path;

    $fqcn = 'App\\Surveys\\ProductNpsSurvey';
    /** @var SurveyDefinition $definition */
    $definition = new $fqcn;
    $survey = $definition->definition();

    $nps = $survey->question('nps');
    $detractor = $survey->question('detractor_reason');

    expect($survey->key())->toBe('product-nps')
        ->and($nps)->not->toBeNull()
        ->and($nps?->type())->toBe(QuestionType::Rating)
        ->and($nps?->getMin())->toBe(0)
        ->and($nps?->getMax())->toBe(10)
        ->and($nps?->isRequired())->toBeTrue()
        ->and($detractor)->not->toBeNull()
        ->and($detractor?->type())->toBe(QuestionType::Textarea)
        ->and($detractor?->getConditions())->toHaveCount(1)
        ->and($detractor?->getConditions()[0]->questionKey)->toBe('nps')
        ->and($detractor?->getConditions()[0]->operator)->toBe(QuestionConditionOperator::LessThanOrEqual)
        ->and($detractor?->getConditions()[0]->value)->toBe(6);
});

it('refuses to overwrite an existing survey without --force and overwrites with --force', function (): void {
    $path = app_path('Surveys/OverwriteTargetSurvey.php');

    File::ensureDirectoryExists(dirname($path));
    File::put($path, "<?php\n// custom existing file\n");

    $this->artisan('make:survey', ['name' => 'OverwriteTargetSurvey'])
        ->expectsOutputToContain('Survey already exists.')
        ->assertFailed();

    expect(File::get($path))->toBe("<?php\n// custom existing file\n");

    $this->artisan('make:survey', [
        'name' => 'OverwriteTargetSurvey',
        '--force' => true,
        '--nps' => true,
    ])->assertSuccessful();

    expect(File::get($path))
        ->toContain('final class OverwriteTargetSurvey implements SurveyDefinition')
        ->toContain("Question::rating('nps'");
});
