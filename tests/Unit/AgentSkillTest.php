<?php

declare(strict_types=1);

it('ships a valid Agent Skill with frontmatter and reference companion', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $skillDir = $packageRoot.'/resources/boost/skills/simple-surveys';
    $skillPath = $skillDir.'/SKILL.md';
    $referencePath = $skillDir.'/references/api-reference.md';

    expect(is_file($skillPath))->toBeTrue()
        ->and(is_file($referencePath))->toBeTrue();

    $contents = file_get_contents($skillPath);
    expect($contents)->toBeString();

    preg_match('/\A---\R(.*?)\R---\R/s', (string) $contents, $matches);
    expect($matches)->not->toBeEmpty();

    $frontmatter = $matches[1];
    expect($frontmatter)->toMatch('/^name:\s*simple-surveys$/m')
        ->and($frontmatter)->toMatch('/^description:/m')
        ->and($contents)->toContain('references/api-reference.md')
        ->and($contents)->toContain('SimpleSurveys::register')
        ->and($contents)->toContain('<x-simple-surveys::widget');
});

it('ships a concise Laravel Boost core guideline wrapped in verbatim', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $guidelinePath = $packageRoot.'/resources/boost/guidelines/core.blade.php';

    expect(is_file($guidelinePath))->toBeTrue();

    $contents = file_get_contents($guidelinePath);
    expect($contents)->toBeString();

    $trimmed = trim((string) $contents);
    expect($trimmed)->toStartWith('@verbatim')
        ->and($trimmed)->toEndWith('@endverbatim')
        ->and(strlen($trimmed))->toBeLessThan(1500)
        ->and($trimmed)->toContain('SimpleSurveys::register')
        ->and($trimmed)->toContain('<x-simple-surveys::widget')
        ->and($trimmed)->toContain('viewSimpleSurveys')
        ->and($trimmed)->toContain('simple-surveys');
});

it('exposes the skill for non-Boost Composer discovery and includes resources in dist archives', function (): void {
    $packageRoot = dirname(__DIR__, 2);

    $composerJson = file_get_contents($packageRoot.'/composer.json');
    expect($composerJson)->toBeString();

    /** @var array{extra?: array{ai-agent-skill?: string}} $composer */
    $composer = json_decode((string) $composerJson, true, 512, JSON_THROW_ON_ERROR);
    $skillRelativePath = $composer['extra']['ai-agent-skill'] ?? null;

    expect($skillRelativePath)->toBe('resources/boost/skills/simple-surveys/SKILL.md')
        ->and(is_file($packageRoot.'/'.$skillRelativePath))->toBeTrue();

    $gitattributes = (string) file_get_contents($packageRoot.'/.gitattributes');
    expect($gitattributes)->not->toMatch('/^\/?resources(?:\/boost)?\s+export-ignore$/m');
});
