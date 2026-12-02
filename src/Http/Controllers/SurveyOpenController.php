<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Http\Controllers;

use DanielCristea\SimpleSurveys\Events\SurveyOpened;
use DanielCristea\SimpleSurveys\Models\SurveyOpen;
use DanielCristea\SimpleSurveys\Services\SurveyInteractionHelper;
use DanielCristea\SimpleSurveys\Services\SurveySynchronizer;
use DanielCristea\SimpleSurveys\Services\SurveyTrackingContextResolver;
use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class SurveyOpenController
{
    public function __construct(
        private readonly SurveyInteractionHelper $interaction,
        private readonly SurveySynchronizer $synchronizer,
        private readonly SurveyTrackingContextResolver $trackingContext,
    ) {}

    public function __invoke(Request $request, string $surveyKey): JsonResponse|RedirectResponse
    {
        $user = $this->interaction->resolveRespondent($request);
        $survey = $this->interaction->findSurveyOrFail($surveyKey);
        $this->interaction->assertEligible($survey, $user);

        $open = $this->persistOpen($survey, $user);

        if ($open !== null) {
            $context = array_filter([
                'url' => $this->trackingContext->resolveUrl($request),
            ], static fn (mixed $value): bool => $value !== null);

            $tracking = $this->trackingContext->resolveTracking($request, $user, $survey);

            SurveyOpened::dispatch($survey, $open, $user, $context, $tracking);
        }

        return $this->interaction->respond($request, [
            'status' => 'opened',
            'survey_key' => $survey->key(),
        ]);
    }

    private function persistOpen(Survey $survey, Model $user): ?SurveyOpen
    {
        return $this->interaction->transactionWithRetry(function () use ($survey, $user): SurveyOpen {
            $record = $this->synchronizer->sync($survey);
            $now = now();

            $existing = SurveyOpen::query()
                ->forSurvey($record)
                ->forRespondent($user)
                ->first();

            if ($existing !== null) {
                $existing->update([
                    'open_count' => $existing->open_count + 1,
                    'last_opened_at' => $now,
                ]);

                return $existing;
            }

            return SurveyOpen::query()->create([
                'survey_id' => $record->getKey(),
                'respondent_type' => $user->getMorphClass(),
                'respondent_id' => $user->getKey(),
                'open_count' => 1,
                'first_opened_at' => $now,
                'last_opened_at' => $now,
            ]);
        });
    }
}
