<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Services;

use Closure;
use DanielCristea\SimpleSurveys\Models\SurveyRecord;
use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SurveyInteractionHelper
{
    public function __construct(
        private readonly SurveyRegistry $registry,
        private readonly SurveyEligibilityResolver $eligibility,
        private readonly SurveyTranslator $translator,
    ) {}

    public function resolveRespondent(Request $request): Model&Authenticatable
    {
        $guard = config('simple-surveys.guard');
        $user = $request->user(is_string($guard) ? $guard : null);

        if (! $user instanceof Model) {
            abort(401, $this->translator->ui('errors.unauthenticated'));
        }

        return $user;
    }

    public function findSurveyOrFail(string $surveyKey): Survey
    {
        $survey = $this->registry->find($surveyKey);

        if ($survey === null) {
            abort(404, $this->translator->ui('errors.not_found'));
        }

        return $survey;
    }

    public function assertEligible(Survey $survey, Model&Authenticatable $user): void
    {
        if (! $this->eligibility->isEligible($survey, $user)) {
            abort(403, $this->translator->ui('errors.not_eligible'));
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        return DB::connection((new SurveyRecord)->getConnectionName())->transaction($callback);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T|null
     */
    public function transactionWithRetry(Closure $callback, int $maxAttempts = 3, bool $rethrowOnExhaust = false): mixed
    {
        $attempts = 0;

        while (true) {
            try {
                return $this->transaction($callback);
            } catch (UniqueConstraintViolationException $exception) {
                if (++$attempts >= $maxAttempts) {
                    if ($rethrowOnExhaust) {
                        throw $exception;
                    }

                    return null;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $json
     */
    public function respond(
        Request $request,
        array $json,
        int $status = 200,
        ?string $flashMessage = null,
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return new JsonResponse($json, $status);
        }

        $redirect = back();

        return $flashMessage !== null
            ? $redirect->with('simple_surveys_status', $flashMessage)
            : $redirect;
    }
}
