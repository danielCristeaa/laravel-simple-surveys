<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Services;

use Carbon\CarbonInterface;
use DanielCristea\SimpleSurveys\Enums\QuestionType;
use DanielCristea\SimpleSurveys\Enums\SurveyStatus;
use DanielCristea\SimpleSurveys\Models\SurveyQuestion;
use DanielCristea\SimpleSurveys\Models\SurveyRecord;
use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Support\Collection;

final class SurveySynchronizer
{
    public function __construct(
        private readonly SurveyRegistry $registry,
        private readonly SurveyStatusResolver $statusResolver,
    ) {}

    public function sync(Survey $survey): SurveyRecord
    {
        $existing = SurveyRecord::query()
            ->byKey($survey->key())
            ->with('questions')
            ->first();

        $questionsChanged = false;

        if ($existing === null) {
            $record = SurveyRecord::query()->create([
                'key' => $survey->key(),
                'title' => $survey->getTitle(),
                'banner_text' => $survey->getBannerText(),
                'description' => $survey->getDescription(),
                'status' => $survey->status(),
                'starts_at' => $survey->getStartsAt(),
                'ends_at' => $survey->getEndsAt(),
                'dismissible' => $survey->isDismissible(),
                'priority' => $survey->getPriority(),
            ]);

            $existingQuestionsByKey = [];
            $questionsChanged = true;
        } else {
            $attributes = [
                'title' => $survey->getTitle(),
                'banner_text' => $survey->getBannerText(),
                'description' => $survey->getDescription(),
                'dismissible' => $survey->isDismissible(),
                'priority' => $survey->getPriority(),
            ];

            if ($existing->status_override === null) {
                $startsAt = $survey->getStartsAt();
                $endsAt = $survey->getEndsAt();

                $attributes['status'] = match (true) {
                    $survey->isDraft() => SurveyStatus::Draft,
                    $survey->isClosed() => SurveyStatus::Closed,
                    default => $this->statusResolver->resolveForWindow($startsAt, $endsAt),
                };
                $attributes['starts_at'] = $startsAt;
                $attributes['ends_at'] = $endsAt;
            }

            if ($this->recordNeedsUpdate($existing, $attributes)) {
                $existing->update($attributes);
            }

            $record = $existing;

            /** @var array<string, SurveyQuestion> $existingQuestionsByKey */
            $existingQuestionsByKey = [];
            foreach ($existing->questions as $existingQuestion) {
                $existingQuestionsByKey[$existingQuestion->key] = $existingQuestion;
            }
        }

        foreach ($survey->getQuestions() as $index => $question) {
            $constraints = array_filter([
                'min' => $question->getMin(),
                'max' => $question->getMax(),
                'step' => $question->getStep(),
                'max_length' => $question->getMaxLength(),
                'min_label' => $question->getMinLabel(),
                'max_label' => $question->getMaxLabel(),
            ], static fn (mixed $value): bool => $value !== null);

            $questionAttributes = [
                'type' => $question->type(),
                'label' => $question->label(),
                'help_text' => $question->getHelpText(),
                'placeholder' => $question->getPlaceholder(),
                'options' => $question->getOptions() !== [] ? $question->getOptions() : null,
                'constraints' => $constraints !== [] ? $constraints : null,
                'is_required' => $question->isRequired(),
                'sort_order' => $index,
            ];

            $existingQuestion = $existingQuestionsByKey[$question->key()] ?? null;

            if ($existingQuestion === null) {
                SurveyQuestion::query()->updateOrCreate(
                    [
                        'survey_id' => $record->getKey(),
                        'key' => $question->key(),
                    ],
                    $questionAttributes,
                );
                $questionsChanged = true;
            } elseif ($this->questionNeedsUpdate($existingQuestion, $questionAttributes)) {
                $existingQuestion->update($questionAttributes);
                $questionsChanged = true;
            }
        }

        if ($questionsChanged) {
            $record->load('questions');
        }

        return $record;
    }

    /**
     * @return Collection<int, SurveyRecord>
     */
    public function syncAll(): Collection
    {
        /** @var array<int, SurveyRecord> $records */
        $records = [];

        foreach ($this->registry->all() as $survey) {
            $records[] = $this->sync($survey);
        }

        return new Collection($records);
    }

    /**
     * @param  array{
     *     title: string,
     *     banner_text: string,
     *     description: string|null,
     *     dismissible: bool,
     *     priority: int,
     *     status?: SurveyStatus,
     *     starts_at?: CarbonInterface|null,
     *     ends_at?: CarbonInterface|null
     * }  $attributes
     */
    private function recordNeedsUpdate(SurveyRecord $existing, array $attributes): bool
    {
        if (
            $existing->title !== $attributes['title']
            || $existing->banner_text !== $attributes['banner_text']
            || $existing->description !== $attributes['description']
            || (bool) $existing->dismissible !== $attributes['dismissible']
            || (int) $existing->priority !== $attributes['priority']
        ) {
            return true;
        }

        if (array_key_exists('status', $attributes)) {
            if (
                $existing->status !== $attributes['status']
                || ! $this->datesEqual($existing->starts_at, $attributes['starts_at'] ?? null)
                || ! $this->datesEqual($existing->ends_at, $attributes['ends_at'] ?? null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{
     *     type: QuestionType,
     *     label: string,
     *     help_text: string|null,
     *     placeholder: string|null,
     *     options: array<string, string>|null,
     *     constraints: array<string, mixed>|null,
     *     is_required: bool,
     *     sort_order: int
     * }  $attributes
     */
    private function questionNeedsUpdate(SurveyQuestion $existing, array $attributes): bool
    {
        return $existing->type !== $attributes['type']
            || $existing->label !== $attributes['label']
            || $existing->help_text !== $attributes['help_text']
            || $existing->placeholder !== $attributes['placeholder']
            || ! $this->mapsEqual($existing->options, $attributes['options'])
            || ! $this->mapsEqual($existing->constraints, $attributes['constraints'])
            || (bool) $existing->is_required !== $attributes['is_required']
            || (int) $existing->sort_order !== $attributes['sort_order'];
    }

    /**
     * Compare two nullable associative arrays ignoring key order (MySQL JSON columns reorder object keys).
     *
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>|null  $b
     */
    private function mapsEqual(?array $a, ?array $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        ksort($a);
        ksort($b);

        return $a === $b;
    }

    private function datesEqual(?CarbonInterface $a, ?CarbonInterface $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        return $a->equalTo($b);
    }
}
