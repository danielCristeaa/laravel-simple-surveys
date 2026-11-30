<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Concerns;

use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Models\SurveyResponse;
use Illuminate\Database\Eloquent\Relations\MorphMany;

// @phpstan-ignore trait.unused
trait HasSurveyResponses
{
    /**
     * @return MorphMany<SurveyResponse, $this>
     */
    public function surveyResponses(): MorphMany
    {
        return $this->morphMany(SurveyResponse::class, 'respondent');
    }

    public function forgetSurveyData(): int
    {
        return SimpleSurveys::forgetRespondent($this);
    }

    public function anonymizeSurveyData(): int
    {
        return SimpleSurveys::anonymizeRespondent($this);
    }
}
