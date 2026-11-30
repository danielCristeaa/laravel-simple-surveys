<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Models\Concerns;

/**
 * @internal
 */
trait UsesConfiguredConnection
{
    public function getConnectionName(): ?string
    {
        $configured = config('simple-surveys.connection');

        return is_string($configured) && $configured !== ''
            ? $configured
            : parent::getConnectionName();
    }
}
