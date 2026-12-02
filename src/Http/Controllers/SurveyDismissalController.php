<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Http\Controllers;

use DanielCristea\SimpleSurveys\Events\SurveyDismissed;
use DanielCristea\SimpleSurveys\Models\SurveyDismissal;
use DanielCristea\SimpleSurveys\Models\SurveyRecord;
use DanielCristea\SimpleSurveys\Models\SurveyResponse;
use DanielCristea\SimpleSurveys\Services\SurveyInteractionHelper;
use DanielCristea\SimpleSurveys\Services\SurveySynchronizer;
use DanielCristea\SimpleSurveys\Services\SurveyTrackingContextResolver;
use DanielCristea\SimpleSurveys\Services\SurveyTranslator;
use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class SurveyDismissalController
{
    public function __construct(
        private readonly SurveyInteractionHelper $interaction,
        private readonly SurveySynchronizer $synchronizer,
        private readonly SurveyTrackingContextResolver $trackingContext,
        private readonly SurveyTranslator $translator,
    ) {}

    public function __invoke(Request $request, string $surveyKey): JsonResponse|RedirectResponse
    {
        $user = $this->interaction->resolveRespondent($request);
        $survey = $this->interaction->findSurveyOrFail($surveyKey);

        if (! $survey->isDismissible()) {
            abort(403, $this->translator->ui('errors.not_dismissible'));
        }

        $existingRecord = SurveyRecord::query()->byKey($survey->key())->first();

        if ($existingRecord !== null) {
            $existingDismissal = SurveyDismissal::query()
                ->forSurvey($existingRecord)
                ->forRespondent($user)
                ->first();

            if ($existingDismissal !== null && ! $survey->isDismissalExpired($existingDismissal->dismissed_at)) {
                return $this->interaction->respond($request, [
                    'status' => 'dismissed',
                    'survey_key' => $survey->key(),
                ]);
            }

            $alreadyCompleted = SurveyResponse::query()
                ->forSurvey($existingRecord)
                ->forRespondent($user)
                ->exists();

            if ($alreadyCompleted) {
                abort(409, $this->translator->ui('errors.already_completed'));
            }
        }

        $this->interaction->assertEligible($survey, $user);

        $source = $this->trackingContext->resolveDismissalSource($request);

        [$dismissal, $shouldDispatch] = $this->persistDismissal($survey, $user, $source);

        if ($dismissal !== null && $shouldDispatch) {
            $context = array_filter([
                'url' => $this->trackingContext->resolveUrl($request),
                'source' => $source,
            ], static fn (mixed $value): bool => $value !== null);

            $tracking = $this->trackingContext->resolveTracking($request, $user, $survey);

            SurveyDismissed::dispatch($survey, $dismissal, $user, $context, $tracking);
        }

        return $this->interaction->respond($request, [
            'status' => 'dismissed',
            'survey_key' => $survey->key(),
        ]);
    }

    /**
     * @return array{0: SurveyDismissal|null, 1: bool}
     */
    private function persistDismissal(Survey $survey, Model $user, ?string $source): array
    {
        return $this->interaction->transactionWithRetry(function () use ($survey, $user, $source): array {
            $record = $this->synchronizer->sync($survey);

            $existing = SurveyDismissal::query()
                ->forSurvey($record)
                ->forRespondent($user)
                ->first();

            if ($existing !== null) {
                if (! $survey->isDismissalExpired($existing->dismissed_at)) {
                    return [$existing, false];
                }

                $existing->update([
                    'dismissed_at' => now(),
                    'source' => $source,
                    'dismiss_count' => $existing->dismiss_count + 1,
                ]);

                return [$existing, true];
            }

            $created = SurveyDismissal::query()->create([
                'survey_id' => $record->getKey(),
                'respondent_type' => $user->getMorphClass(),
                'respondent_id' => $user->getKey(),
                'dismissed_at' => now(),
                'source' => $source,
                'dismiss_count' => 1,
            ]);

            return [$created, true];
        }) ?? [null, false];
    }
}
