<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Http\Controllers;

use DanielCristea\SimpleSurveys\Events\SurveySeen;
use DanielCristea\SimpleSurveys\Models\SurveyImpression;
use DanielCristea\SimpleSurveys\Services\SurveyInteractionHelper;
use DanielCristea\SimpleSurveys\Services\SurveySynchronizer;
use DanielCristea\SimpleSurveys\Services\SurveyTrackingContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class SurveyImpressionController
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

        if (! config('simple-surveys.tracking.impressions', true)) {
            return $this->interaction->respond($request, [
                'status' => 'disabled',
                'survey_key' => $survey->key(),
            ]);
        }

        $createdImpression = $this->interaction->transaction(function () use ($survey, $user): ?SurveyImpression {
            $record = $this->synchronizer->sync($survey);
            $now = now();

            $inserted = SurveyImpression::query()->insertOrIgnore([
                'survey_id' => $record->getKey(),
                'respondent_type' => $user->getMorphClass(),
                'respondent_id' => $user->getKey(),
                'first_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 0) {
                return null;
            }

            return SurveyImpression::query()
                ->forSurvey($record)
                ->forRespondent($user)
                ->first();
        });

        if ($createdImpression !== null) {
            $context = array_filter([
                'url' => $this->trackingContext->resolveUrl($request),
            ], static fn (mixed $value): bool => $value !== null);

            $tracking = $this->trackingContext->resolveTracking($request, $user, $survey);

            SurveySeen::dispatch($survey, $createdImpression, $user, $context, $tracking);
        }

        return $this->interaction->respond($request, [
            'status' => 'seen',
            'survey_key' => $survey->key(),
        ]);
    }
}
