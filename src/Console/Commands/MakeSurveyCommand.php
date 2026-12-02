<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Console\Commands;

use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;

final class MakeSurveyCommand extends GeneratorCommand
{
    protected $signature = 'make:survey
        {name : The name of the survey class}
        {--key= : Custom survey key (defaults to kebab-case of the class name without the Survey suffix)}
        {--nps : Generate an NPS (0-10) starter survey template}
        {--f|force : Create the class even if the survey already exists}';

    protected $description = 'Create a new SurveyDefinition class';

    protected $type = 'Survey';

    /**
     * Execute the console command.
     *
     * @return bool|null
     */
    public function handle()
    {
        $keyOption = $this->option('key');

        if (is_string($keyOption)) {
            $trimmedKey = trim($keyOption);

            if ($trimmedKey === '') {
                $this->fail('The --key option cannot be empty.');
            }

            if (preg_match(Survey::KEY_PATTERN, $trimmedKey) !== 1) {
                $this->fail('The --key option must start with a lowercase letter or digit and contain only lowercase letters, digits, hyphens, and underscores.');
            }
        }

        if ($this->isReservedName($this->getNameInput())) {
            $this->fail('The name "'.$this->getNameInput().'" is reserved by PHP.');
        }

        if (! $this->option('force') && $this->alreadyExists($this->getNameInput())) {
            $this->fail($this->type.' already exists.');
        }

        if (parent::handle() === false) {
            return false;
        }

        $fqcn = $this->qualifyClass($this->getNameInput());

        $this->line(sprintf('Register in AppServiceProvider: <comment>SimpleSurveys::register(%s::class);</comment>', $fqcn));

        return null;
    }

    protected function getStub(): string
    {
        return (bool) $this->option('nps')
            ? $this->resolveStubPath('/stubs/survey.nps.stub')
            : $this->resolveStubPath('/stubs/survey.stub');
    }

    protected function resolveStubPath(string $stub): string
    {
        $customPath = $this->laravel->basePath(trim($stub, '/'));

        return file_exists($customPath)
            ? $customPath
            : dirname(__DIR__, 3).$stub;
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Surveys';
    }

    protected function buildClass($name): string
    {
        $stub = parent::buildClass($name);
        $key = $this->resolveSurveyKey($name);
        $escapedKey = $this->escapeSingleQuotedString($key);
        $escapedTitle = $this->escapeSingleQuotedString(Str::headline($key));

        $stub = str_replace(
            ['{{ key }}', '{{key}}', '{{ title }}', '{{title}}'],
            [$escapedKey, $escapedKey, $escapedTitle, $escapedTitle],
            $stub,
        );

        return $this->resolveImportCollisions($stub, class_basename($name));
    }

    /**
     * @return array<string, array{string, string}>
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'name' => ['What should the survey be named?', 'E.g. OnboardingFeedbackSurvey'],
        ];
    }

    private function resolveSurveyKey(string $name): string
    {
        $keyOption = $this->option('key');

        if (is_string($keyOption) && trim($keyOption) !== '') {
            return trim($keyOption);
        }

        $basename = class_basename($name);
        $stripped = str_ends_with($basename, 'Survey')
            ? substr($basename, 0, -6)
            : $basename;

        return Str::kebab($stripped !== '' ? $stripped : $basename);
    }

    private function resolveImportCollisions(string $stub, string $className): string
    {
        return match ($className) {
            'Survey' => str_replace(
                [
                    'use DanielCristea\SimpleSurveys\Survey;',
                    'public function definition(): Survey',
                    'return Survey::make(',
                ],
                [
                    'use DanielCristea\SimpleSurveys\Survey as BaseSurvey;',
                    'public function definition(): BaseSurvey',
                    'return BaseSurvey::make(',
                ],
                $stub,
            ),
            'Question' => str_replace(
                [
                    'use DanielCristea\SimpleSurveys\Question;',
                    'Question::',
                ],
                [
                    'use DanielCristea\SimpleSurveys\Question as SurveyQuestion;',
                    'SurveyQuestion::',
                ],
                $stub,
            ),
            'SurveyDefinition' => str_replace(
                [
                    'use DanielCristea\SimpleSurveys\Contracts\SurveyDefinition;',
                    'implements SurveyDefinition',
                ],
                [
                    'use DanielCristea\SimpleSurveys\Contracts\SurveyDefinition as SurveyDefinitionContract;',
                    'implements SurveyDefinitionContract',
                ],
                $stub,
            ),
            default => $stub,
        };
    }

    private function escapeSingleQuotedString(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }
}
