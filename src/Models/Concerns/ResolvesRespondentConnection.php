<?php

declare(strict_types=1);

namespace DanielCristea\SimpleSurveys\Models\Concerns;

use DanielCristea\SimpleSurveys\Models\Relations\RespondentMorphTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Ensures polymorphic respondent queries execute against the respondent
 * model's own connection when simple-surveys uses a separate connection.
 *
 * @internal
 */
trait ResolvesRespondentConnection
{
    /**
     * @param  string  $target
     * @param  string  $name
     * @param  string  $type
     * @param  string  $id
     * @param  string|null  $ownerKey
     * @return MorphTo<Model, $this>
     */
    protected function morphInstanceTo($target, $name, $type, $id, $ownerKey)
    {
        $configured = config('simple-surveys.connection');

        if (! is_string($configured) || $configured === '') {
            return parent::morphInstanceTo($target, $name, $type, $id, $ownerKey);
        }

        $class = static::getActualClassNameForMorph($target);

        /** @var Model $instance */
        $instance = new $class;

        return $this->newMorphTo(
            $instance->newQuery(),
            $this,
            $id,
            $ownerKey ?? $instance->getKeyName(),
            $type,
            $name,
        );
    }

    /**
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $parent
     * @param  string  $foreignKey
     * @param  string|null  $ownerKey
     * @param  string  $type
     * @param  string  $relation
     * @return MorphTo<TRelatedModel, TDeclaringModel>
     */
    protected function newMorphTo(Builder $query, Model $parent, $foreignKey, $ownerKey, $type, $relation)
    {
        $configured = config('simple-surveys.connection');

        if (! is_string($configured) || $configured === '') {
            return parent::newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
        }

        return new RespondentMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }
}
