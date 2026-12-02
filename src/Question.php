<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys;

use DanielCristea\SimpleSurveys\Enums\QuestionConditionOperator;
use DanielCristea\SimpleSurveys\Enums\QuestionType;
use InvalidArgumentException;

final class Question
{
    public const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';

    private ?string $helpText = null;

    private ?string $placeholder = null;

    private bool $required = false;

    /** @var array<string, string> */
    private array $options = [];

    private int|float|null $min = null;

    private int|float|null $max = null;

    private int|float|null $step = null;

    private ?int $maxLength = null;

    private ?string $minLabel = null;

    private ?string $maxLabel = null;

    /** @var array<int, mixed> */
    private array $rules = [];

    /** @var array<int, QuestionCondition> */
    private array $conditions = [];

    private function __construct(
        private readonly string $key,
        private readonly QuestionType $type,
        private readonly string $label,
    ) {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Question key cannot be empty.');
        }

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(
                "Invalid question key [{$key}]. Keys must start with a lowercase letter or digit and contain only lowercase letters, digits, hyphens, and underscores."
            );
        }

        if ($type === QuestionType::Rating) {
            $this->min = 1;
            $this->max = 5;
        }
    }

    public static function text(string $key, string $label): self
    {
        return new self($key, QuestionType::Text, $label);
    }

    public static function textarea(string $key, string $label): self
    {
        return new self($key, QuestionType::Textarea, $label);
    }

    public static function number(string $key, string $label): self
    {
        return new self($key, QuestionType::Number, $label);
    }

    public static function select(string $key, string $label): self
    {
        return new self($key, QuestionType::Select, $label);
    }

    public static function radio(string $key, string $label): self
    {
        return new self($key, QuestionType::Radio, $label);
    }

    public static function checkbox(string $key, string $label): self
    {
        return new self($key, QuestionType::Checkbox, $label);
    }

    public static function rating(string $key, string $label): self
    {
        return new self($key, QuestionType::Rating, $label);
    }

    public static function nps(string $key, string $label): self
    {
        return self::rating($key, $label)
            ->scale(0, 10)
            ->scaleLabels('Not at all likely', 'Extremely likely');
    }

    public static function boolean(string $key, string $label): self
    {
        return new self($key, QuestionType::Boolean, $label);
    }

    public function helpText(?string $helpText): self
    {
        $this->helpText = $helpText;

        return $this;
    }

    public function placeholder(?string $placeholder): self
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function optional(): self
    {
        $this->required = false;

        return $this;
    }

    /**
     * @param  array<int|string, string>  $options
     */
    public function options(array $options): self
    {
        $normalized = [];

        if (array_is_list($options)) {
            foreach ($options as $option) {
                $normalized[$option] = $option;
            }
        } else {
            foreach ($options as $value => $label) {
                $normalized[(string) $value] = $label;
            }
        }

        $this->options = $normalized;

        return $this;
    }

    public function min(int|float|null $min): self
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float|null $max): self
    {
        $this->max = $max;

        return $this;
    }

    public function step(int|float|null $step): self
    {
        $this->step = $step;

        return $this;
    }

    public function scale(int $min, int $max): self
    {
        if ($min >= $max) {
            throw new InvalidArgumentException('Rating scale minimum must be less than maximum.');
        }

        $this->min = $min;
        $this->max = $max;

        return $this;
    }

    public function scaleLabels(?string $minLabel, ?string $maxLabel): self
    {
        $this->minLabel = $this->normalizeScaleLabel($minLabel);
        $this->maxLabel = $this->normalizeScaleLabel($maxLabel);

        return $this;
    }

    public function maxLength(?int $maxLength): self
    {
        $this->maxLength = $maxLength;

        return $this;
    }

    /**
     * @param  array<int, mixed>  $rules
     */
    public function rules(array $rules): self
    {
        $this->rules = $rules;

        return $this;
    }

    /**
     * Show this question only when another question's answer satisfies the condition.
     *
     * Supports both 2-argument equality shorthand (`when('source', 'other')`) and
     * 3-argument operator comparisons (`when('score', '<=', 3)`). Multiple chained
     * `when()` calls are combined with logical AND.
     */
    public function when(string $questionKey, mixed $operatorOrValue, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $operator = QuestionConditionOperator::Equals;
            $expected = $operatorOrValue;
        } else {
            if (! $operatorOrValue instanceof QuestionConditionOperator && ! is_string($operatorOrValue)) {
                throw new InvalidArgumentException('Condition operator must be a string or QuestionConditionOperator.');
            }

            $operator = $operatorOrValue;
            $expected = $value;
        }

        return $this->addCondition(new QuestionCondition($questionKey, $operator, $expected));
    }

    /**
     * Show this question when another question's answer matches any value in the given list.
     *
     * @param  array<int, string|int|float|bool>  $values
     */
    public function whenIn(string $questionKey, array $values): self
    {
        return $this->addCondition(new QuestionCondition($questionKey, QuestionConditionOperator::In, $values));
    }

    /**
     * Show this question when another question's answer is not in the given list.
     *
     * @param  array<int, string|int|float|bool>  $values
     */
    public function whenNotIn(string $questionKey, array $values): self
    {
        return $this->addCondition(new QuestionCondition($questionKey, QuestionConditionOperator::NotIn, $values));
    }

    /**
     * Show this question when another question's answer contains the given value.
     */
    public function whenContains(string $questionKey, string|int|float|bool $value): self
    {
        return $this->addCondition(new QuestionCondition($questionKey, QuestionConditionOperator::Contains, $value));
    }

    /**
     * Show this question when another question's answer does not contain the given value.
     */
    public function whenNotContains(string $questionKey, string|int|float|bool $value): self
    {
        return $this->addCondition(new QuestionCondition($questionKey, QuestionConditionOperator::NotContains, $value));
    }

    public function key(): string
    {
        return $this->key;
    }

    public function type(): QuestionType
    {
        return $this->type;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function getHelpText(): ?string
    {
        return $this->helpText;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    /**
     * @return array<string, string>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function getMin(): int|float|null
    {
        return $this->min;
    }

    public function getMax(): int|float|null
    {
        return $this->max;
    }

    public function getStep(): int|float|null
    {
        return $this->step;
    }

    public function getMaxLength(): ?int
    {
        return $this->maxLength;
    }

    public function getMinLabel(): ?string
    {
        return $this->minLabel;
    }

    public function getMaxLabel(): ?string
    {
        return $this->maxLabel;
    }

    /**
     * @return array<int, mixed>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * @return array<int, QuestionCondition>
     */
    public function getConditions(): array
    {
        return $this->conditions;
    }

    public function isConditional(): bool
    {
        return $this->conditions !== [];
    }

    private function addCondition(QuestionCondition $condition): self
    {
        if ($condition->questionKey === $this->key) {
            throw new InvalidArgumentException("Question [{$this->key}] cannot depend on itself.");
        }

        $this->conditions[] = $condition;

        return $this;
    }

    private function normalizeScaleLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $trimmed = trim($label);

        return $trimmed !== '' ? $trimmed : null;
    }
}
