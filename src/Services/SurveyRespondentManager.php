<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Services;

use DanielCristea\SimpleSurveys\Models\SurveyAnswer;
use DanielCristea\SimpleSurveys\Models\SurveyDismissal;
use DanielCristea\SimpleSurveys\Models\SurveyImpression;
use DanielCristea\SimpleSurveys\Models\SurveyOpen;
use DanielCristea\SimpleSurveys\Models\SurveyResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SurveyRespondentManager
{
    /**
     * @var list<string>
     */
    private const NON_PII_METADATA_KEYS = [
        'duration_ms',
        'locale',
    ];

    /**
     * Permanently delete all survey data for the given respondent inside a transaction.
     *
     * Deletes child answer rows for the respondent's responses, then deletes all response,
     * dismissal, open, and impression rows belonging to the respondent.
     *
     * @return int Total number of deleted respondent activity rows (responses + dismissals + opens + impressions).
     */
    public function forget(Model $respondent): int
    {
        if ($respondent->getKey() === null) {
            return 0;
        }

        $deleted = DB::connection($this->resolveConnection())->transaction(static function () use ($respondent): int {
            $responseIds = SurveyResponse::query()
                ->forRespondent($respondent)
                ->pluck('id');

            foreach ($responseIds->chunk(500) as $chunk) {
                SurveyAnswer::query()
                    ->whereIn('response_id', $chunk->all())
                    ->delete();
            }

            $count = 0;
            $count += self::asInt(SurveyResponse::query()->forRespondent($respondent)->delete());
            $count += self::asInt(SurveyDismissal::query()->forRespondent($respondent)->delete());
            $count += self::asInt(SurveyOpen::query()->forRespondent($respondent)->delete());
            $count += self::asInt(SurveyImpression::query()->forRespondent($respondent)->delete());

            return $count;
        });

        return self::asInt($deleted);
    }

    /**
     * Anonymize all survey activity for the given respondent inside a transaction while preserving
     * aggregate survey metrics and answers.
     *
     * Replaces respondent_type with a unique anonymous morph marker and respondent_id with a
     * key-type-appropriate sentinel across responses, dismissals, opens, and impressions, and
     * scrubs PII keys from response metadata while retaining non-PII aggregate stats.
     *
     * @return int Total number of updated rows across responses, dismissals, opens, and impressions.
     */
    public function anonymize(Model $respondent): int
    {
        if ($respondent->getKey() === null) {
            return 0;
        }

        $anonymousType = 'anonymous:'.Str::uuid()->toString();
        $anonymousId = $this->anonymousRespondentId();

        $updated = DB::connection($this->resolveConnection())->transaction(function () use ($respondent, $anonymousType, $anonymousId): int {
            $count = 0;

            $responses = SurveyResponse::query()
                ->forRespondent($respondent)
                ->get();

            foreach ($responses as $response) {
                $response->update([
                    'respondent_type' => $anonymousType,
                    'respondent_id' => $anonymousId,
                    'metadata' => $this->scrubMetadata($response->metadata),
                ]);

                $count++;
            }

            $payload = [
                'respondent_type' => $anonymousType,
                'respondent_id' => $anonymousId,
            ];

            $count += self::asInt(SurveyDismissal::query()->forRespondent($respondent)->update($payload));
            $count += self::asInt(SurveyOpen::query()->forRespondent($respondent)->update($payload));
            $count += self::asInt(SurveyImpression::query()->forRespondent($respondent)->update($payload));

            return $count;
        });

        return self::asInt($updated);
    }

    private function anonymousRespondentId(): int|string
    {
        return match (config('simple-surveys.respondent_key_type', 'id')) {
            'uuid' => '00000000-0000-0000-0000-000000000000',
            'ulid' => '00000000000000000000000000',
            default => 0,
        };
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    private function scrubMetadata(?array $metadata): ?array
    {
        if ($metadata === null || $metadata === []) {
            return null;
        }

        $preserved = array_filter(
            array_intersect_key($metadata, array_flip(self::NON_PII_METADATA_KEYS)),
            static fn (mixed $value): bool => $value !== null,
        );

        return $preserved !== [] ? $preserved : null;
    }

    private function resolveConnection(): ?string
    {
        $configured = config('simple-surveys.connection');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : null;
    }

    private static function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
