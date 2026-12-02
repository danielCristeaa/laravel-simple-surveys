<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class DispatchSurveyWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const TIMESTAMP_HEADER = 'X-Simple-Surveys-Timestamp';

    public const DELIVERY_HEADER = 'X-Simple-Surveys-Delivery';

    public const DEFAULT_TOLERANCE_SECONDS = 300;

    public int $tries;

    /** @var array<int, int> */
    public array $backoff;

    public readonly string $deliveryId;

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @param  array<int, int>  $backoff
     */
    public function __construct(
        public readonly string $url,
        public readonly string $eventName,
        public readonly array $payload,
        public readonly ?string $secret = null,
        public readonly string $signatureHeader = 'X-Simple-Surveys-Signature',
        public readonly array $headers = [],
        public readonly int $timeout = 5,
        int $tries = 3,
        array $backoff = [10, 60, 300],
        ?string $deliveryId = null,
    ) {
        $this->tries = max(1, $tries);
        $this->backoff = $backoff;
        $this->deliveryId = $deliveryId !== null && trim($deliveryId) !== ''
            ? trim($deliveryId)
            : (string) Str::uuid();
    }

    public static function signPayload(string $jsonBody, string $secret, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$jsonBody, $secret);
    }

    public static function verifySignature(
        string $jsonBody,
        string $secret,
        string $signature,
        int $timestamp,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
    ): bool {
        $reference = $now ?? time();

        if ($toleranceSeconds > 0 && abs($reference - $timestamp) > $toleranceSeconds) {
            return false;
        }

        return hash_equals(self::signPayload($jsonBody, $secret, $timestamp), $signature);
    }

    public function handle(): void
    {
        $jsonBody = json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();

        $headers = array_merge([
            'Accept' => 'application/json',
            'X-Simple-Surveys-Event' => $this->eventName,
            self::DELIVERY_HEADER => $this->deliveryId,
            self::TIMESTAMP_HEADER => (string) $timestamp,
        ], $this->headers);

        if ($this->secret !== null && $this->secret !== '') {
            $headers[$this->signatureHeader] = self::signPayload($jsonBody, $this->secret, $timestamp);
        }

        Http::timeout(max(1, $this->timeout))
            ->withHeaders($headers)
            ->withBody($jsonBody, 'application/json')
            ->post($this->url)
            ->throw();
    }
}
