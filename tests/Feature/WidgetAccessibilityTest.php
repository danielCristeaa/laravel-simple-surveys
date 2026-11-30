<?php

declare(strict_types=1);

use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Services\WidgetStyles;
use DanielCristea\SimpleSurveys\Survey;
use DanielCristea\SimpleSurveys\Tests\Support\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Vite;

function parseWidgetDom(string $html): DOMXPath
{
    $dom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return new DOMXPath($dom);
}

it('sets dialog aria-labelledby, title id, tabindex, and center-only aria-modal across widget positions', function (): void {
    $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);

    SimpleSurveys::register(
        Survey::make('a11y-survey')
            ->title('Accessibility Check')
            ->questions([Question::text('feedback', 'Feedback')])
    );

    $this->actingAs($user);

    $centerHtml = Blade::render('<x-simple-surveys::widget position="center" />');
    $centerXpath = parseWidgetDom($centerHtml);

    $centerCard = $centerXpath->query('//*[@data-lss-card]')->item(0);
    $centerTitle = $centerXpath->query('//h3[contains(@class, "lss-card-title")]')->item(0);

    expect($centerCard)->toBeInstanceOf(DOMElement::class)
        ->and($centerTitle)->toBeInstanceOf(DOMElement::class);

    assert($centerCard instanceof DOMElement);
    assert($centerTitle instanceof DOMElement);

    expect($centerTitle->getAttribute('id'))->toBe('lss-widget-a11y-survey-title')
        ->and($centerCard->getAttribute('role'))->toBe('dialog')
        ->and($centerCard->getAttribute('aria-labelledby'))->toBe('lss-widget-a11y-survey-title')
        ->and($centerCard->hasAttribute('aria-label'))->toBeFalse()
        ->and($centerCard->getAttribute('tabindex'))->toBe('-1')
        ->and($centerCard->getAttribute('aria-modal'))->toBe('true');

    foreach (['bottom-right', 'bottom-left', 'top-right', 'top-left'] as $position) {
        $html = Blade::render('<x-simple-surveys::widget position="'.$position.'" />');
        $xpath = parseWidgetDom($html);
        $card = $xpath->query('//*[@data-lss-card]')->item(0);

        expect($card)->toBeInstanceOf(DOMElement::class);
        assert($card instanceof DOMElement);

        expect($card->getAttribute('role'))->toBe('dialog')
            ->and($card->getAttribute('aria-labelledby'))->toBe('lss-widget-a11y-survey-title')
            ->and($card->getAttribute('tabindex'))->toBe('-1')
            ->and($card->hasAttribute('aria-modal'))->toBeFalse();
    }
});

it('uses fieldset and legend for grouped questions and label-for for single-control questions', function (): void {
    $user = User::create(['name' => 'Grace', 'email' => 'grace@example.com']);

    SimpleSurveys::register(
        Survey::make('all-types')
            ->title('All Question Types')
            ->questions([
                Question::text('role', 'Your role')->helpText('Job title')->required(),
                Question::textarea('notes', 'Notes'),
                Question::number('team_size', 'Team size'),
                Question::select('source', 'Source')->options(['docs' => 'Docs', 'github' => 'GitHub']),
                Question::radio('frequency', 'Frequency')->options(['daily' => 'Daily', 'weekly' => 'Weekly'])->helpText('Pick one')->required(),
                Question::checkbox('features', 'Features')->options(['api' => 'API', 'ui' => 'UI']),
                Question::rating('score', 'Score')->scale(1, 5)->required(),
                Question::boolean('recommend', 'Recommend?'),
            ])
    );

    $this->actingAs($user);

    $html = Blade::render('<x-simple-surveys::widget />');
    $xpath = parseWidgetDom($html);

    foreach (['role' => 'input', 'notes' => 'textarea', 'team_size' => 'input', 'source' => 'select'] as $key => $tag) {
        $expectedId = 'lss-widget-all-types-'.$key;
        $label = $xpath->query('//*[@data-lss-field="'.$key.'"]/label[contains(@class, "lss-label")]')->item(0);
        $control = $xpath->query('//*[@data-lss-field="'.$key.'"]/'.$tag.'[@id="'.$expectedId.'"]')->item(0);
        $fieldsetCount = $xpath->query('//*[@data-lss-field="'.$key.'"]//fieldset')->length;

        expect($label)->toBeInstanceOf(DOMElement::class)
            ->and($control)->toBeInstanceOf(DOMElement::class)
            ->and($fieldsetCount)->toBe(0);

        assert($label instanceof DOMElement);
        expect($label->getAttribute('for'))->toBe($expectedId);
    }

    $groupExpectations = [
        'frequency' => 'lss-options',
        'features' => 'lss-options',
        'score' => 'lss-rating-group',
        'recommend' => 'lss-boolean-group',
    ];

    foreach ($groupExpectations as $key => $groupClass) {
        $fieldset = $xpath->query('//*[@data-lss-field="'.$key.'"]/fieldset[contains(@class, "lss-fieldset")]')->item(0);
        $legend = $xpath->query('//*[@data-lss-field="'.$key.'"]/fieldset/legend[contains(@class, "lss-label")]')->item(0);
        $groupContainer = $xpath->query('//*[@data-lss-field="'.$key.'"]/fieldset/div[contains(@class, "'.$groupClass.'")]')->item(0);
        $barePromptLabelCount = $xpath->query('//*[@data-lss-field="'.$key.'"]/label[contains(@class, "lss-label")]')->length;

        expect($fieldset)->toBeInstanceOf(DOMElement::class)
            ->and($legend)->toBeInstanceOf(DOMElement::class)
            ->and($groupContainer)->toBeInstanceOf(DOMElement::class)
            ->and($barePromptLabelCount)->toBe(0);
    }

    $helpInsideFieldset = $xpath->query('//*[@data-lss-field="frequency"]/fieldset/p[contains(@class, "lss-help")]')->item(0);
    expect($helpInsideFieldset)->toBeInstanceOf(DOMElement::class);
});

it('renders polite aria-live field error elements with deterministic ids', function (): void {
    $user = User::create(['name' => 'Linus', 'email' => 'linus@example.com']);

    SimpleSurveys::register(
        Survey::make('error-a11y')
            ->title('Validation A11y')
            ->questions([
                Question::text('role', 'Role')->required(),
                Question::radio('plan', 'Plan')->options(['free' => 'Free', 'pro' => 'Pro'])->required(),
                Question::rating('nps', 'NPS')->scale(1, 5)->required(),
            ])
    );

    $this->actingAs($user);

    $html = Blade::render('<x-simple-surveys::widget />');
    $xpath = parseWidgetDom($html);

    foreach (['role', 'plan', 'nps'] as $key) {
        $errorEl = $xpath->query('//*[@data-lss-field="'.$key.'"]/p[@data-lss-error="answers.'.$key.'"]')->item(0);

        expect($errorEl)->toBeInstanceOf(DOMElement::class);
        assert($errorEl instanceof DOMElement);

        expect($errorEl->getAttribute('id'))->toBe('lss-widget-error-a11y-'.$key.'-error')
            ->and($errorEl->getAttribute('aria-live'))->toBe('polite')
            ->and($errorEl->getAttribute('class'))->toContain('lss-error')
            ->and($errorEl->getAttribute('class'))->toContain('lss-hidden');
    }
});

it('includes focus management, center-modal tab trap, error aria linkage, zero-specificity css, and zero csp-unsafe inline attributes', function (): void {
    $user = User::create(['name' => 'Margaret', 'email' => 'margaret@example.com']);

    SimpleSurveys::register(
        Survey::make('focus-trap')
            ->title('Focus Trap Survey')
            ->questions([
                Question::rating('score', 'Score')->scale(1, 5)->required(),
                Question::textarea('reason', 'Reason')->when('score', '<=', 3)->required(),
            ])
    );

    Vite::useCspNonce('a11y-csp-nonce');
    $this->actingAs($user);

    $html = Blade::render('<x-simple-surveys::widget position="center" />');

    expect($html)
        ->toContain('function getFocusableElements(container)')
        ->toContain('function focusCard()')
        ->toContain('openBtn.isConnected')
        ->toContain('openBtn.focus()')
        ->toContain("event.key === 'Tab' && root.dataset.lssPosition === 'center'")
        ->toContain('function setFieldErrorAria(fieldEl, errorId)')
        ->toContain('function clearFieldErrorAria(scopeEl)')
        ->toContain("target.setAttribute('aria-invalid', 'true')")
        ->toContain("target.setAttribute('aria-describedby', errorId)")
        ->toContain("target.removeAttribute('aria-invalid')")
        ->toContain("target.removeAttribute('aria-describedby')")
        ->toContain('setFieldErrorAria(errorEl.closest(\'[data-lss-field]\'), errorEl.id)')
        ->toContain('clearFieldErrorAria(root)')
        ->toContain('clearFieldErrorAria(fieldEl)');

    // Verify zero CSP-unsafe inline attributes outside <style> and <script> blocks
    $stripped = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html);
    preg_match_all('/<[a-z][^>]*\sstyle\s*=/i', $stripped, $styleMatches);
    preg_match_all('/<[a-z][^>]*\son[a-z]+\s*=/i', $stripped, $eventMatches);

    expect($styleMatches[0])->toBeEmpty()
        ->and($eventMatches[0])->toBeEmpty();

    // Verify zero-specificity fieldset CSS reset rules
    WidgetStyles::flushCache();
    $css = WidgetStyles::css();

    expect($css)
        ->toContain(':where(.lss-fieldset)')
        ->toContain('border: 0;')
        ->toContain('min-inline-size: 0;')
        ->toContain(':where(.lss-fieldset > .lss-label)');
});
