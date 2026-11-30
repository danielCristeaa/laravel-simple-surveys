<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Preserves the respondent model's own database connection instead of forcing
 * the package's secondary connection onto host models during eager loading.
 *
 * @internal
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphTo<TRelatedModel, TDeclaringModel>
 */
final class RespondentMorphTo extends MorphTo
{
    public function createModelByType($type)
    {
        $class = Model::getActualClassNameForMorph($type);

        /** @var TRelatedModel $instance */
        $instance = new $class;

        return $instance;
    }
}
