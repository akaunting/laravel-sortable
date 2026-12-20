<?php

namespace Akaunting\Sortable\Traits;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Support\SortableLink;
use BadMethodCallException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\RelationNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;

trait Sortable
{
    /**
     * @param array|string|null $defaultParameters
     *
     * @throws SortableException
     */
    public function scopeSortable(Builder $query, $defaultParameters = null): Builder
    {
        $sort      = request()->input('sort');
        $direction = request()->input('direction');

        if (is_string($sort) && is_string($direction)
            && request()->filled(['sort', 'direction'])
            && $this->columnExists($this, $sort)) {
            return $this->queryOrderBuilder($query, ['sort' => $sort, 'direction' => $direction]);
        }

        if (is_null($defaultParameters)) {
            $defaultParameters = $this->getDefaultSortable();
        }

        if (! is_null($defaultParameters)) {
            $defaultSortArray = $this->formatToParameters($defaultParameters);

            if (config('sortable.allow_request_modification', true) && ! empty($defaultSortArray)) {
                request()->merge($defaultSortArray);
            }

            return $this->queryOrderBuilder($query, $defaultSortArray);
        }

        return $query;
    }

    /**
     * Returns the first element of defined sortable columns from the Model
     *
     * @return array|null
     */
    private function getDefaultSortable()
    {
        if (config('sortable.default_first_column', false)) {
            $sortBy = Arr::first((array) ($this->sortable ?? []));

            if (! is_null($sortBy)) {
                return [$sortBy => config('sortable.default_direction', 'asc')];
            }
        }

        return null;
    }

    /**
     * @throws SortableException
     */
    private function queryOrderBuilder(Builder $query, array $sortParameters): Builder
    {
        $model = $this;

        list($column, $direction) = $this->parseParameters($sortParameters);

        if (is_null($column)) {
            return $query;
        }

        $explodeResult = SortableLink::explodeSortParameter($column);
        if (! empty($explodeResult)) {
            $relationName = $explodeResult[0];
            $column       = $explodeResult[1];

            if (! $this->isSortableRelation($query->getModel(), $relationName)) {
                throw new SortableException($relationName, 1);
            }

            try {
                $relation = $query->getRelation($relationName);
            } catch (BadMethodCallException|RelationNotFoundException $e) {
                throw new SortableException($relationName, 1, $e);
            }

            if (! $this->isSupportedRelation($relation)) {
                throw new SortableException($relationName, 2);
            }

            $query = $this->queryJoinBuilder($query, $relation);
            $model = $relation->getRelated();
            $table = $this->getRelatedTableAlias($relation);
        } else {
            $table = $model->getTable();
        }

        $method = Str::camel($column) . 'Sortable';

        // The package's own methods (scopeSortable...) must never be reached through a column name
        if (method_exists($model, $method) && ! method_exists(__TRAIT__, $method)) {
            return call_user_func_array([$model, $method], [$query, $direction]);
        }

        if (in_array($column, (array) $this->getSortableProperty($model, 'sortableAs'), true)) {
            $query = $query->orderBy($column, $direction);
        } elseif ($this->columnExists($model, $column)) {
            $query = $query->orderBy($table . '.' . $column, $direction);
        }

        return $query;
    }

    private function parseParameters(array $parameters): array
    {
        $column = Arr::get($parameters, 'sort');
        if (empty($column) || ! is_string($column)) {
            return [null, null];
        }

        $direction = Arr::get($parameters, 'direction');
        $direction = is_string($direction) ? strtolower($direction) : null;

        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = config('sortable.default_direction', 'asc');
        }

        return [$column, $direction];
    }

    /**
     * @param BelongsTo|HasOne|MorphOne $relation
     *
     * @throws SortableException
     */
    private function queryJoinBuilder(Builder $query, $relation): Builder
    {
        $related      = $relation->getRelated();
        $relatedTable = $related->getTable();
        $relatedAlias = $this->getRelatedTableAlias($relation);
        $parentTable  = $relation->getParent()->getTable();

        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            $relatedKey = $relatedAlias . '.' . $relation->getForeignKeyName();
            $parentKey  = $relation->getQualifiedParentKeyName();
        } elseif ($relation instanceof BelongsTo) {
            $relatedKey = $relatedAlias . '.' . $relation->getOwnerKeyName();
            $parentKey  = $relation->getQualifiedForeignKeyName();
        } else {
            throw new SortableException(get_class($relation), 2);
        }

        $joinTable = ($relatedAlias === $relatedTable) ? $relatedTable : $relatedTable . ' as ' . $relatedAlias;

        $constraints = function ($join) use ($relation, $related, $relatedAlias, $parentKey, $relatedKey) {
            $join->on($parentKey, '=', $relatedKey);

            // Only join the morph type of the parent, not the rows of other models with the same id
            if ($relation instanceof MorphOne) {
                $join->where($relatedAlias . '.' . $relation->getMorphType(), '=', $relation->getMorphClass());
            }

            // Soft deleted related rows must not affect the order or duplicate the parent rows
            if (method_exists($related, 'getDeletedAtColumn')) {
                $join->whereNull($relatedAlias . '.' . $related->getDeletedAtColumn());
            }
        };

        return $this->formJoin($query, $parentTable, $joinTable, $constraints);
    }

    /**
     * The joined table gets an alias when the relation points to the same table (parent, children...),
     * the base table keeps its name so global scopes (company, soft deletes...) still apply to it.
     */
    private function getRelatedTableAlias($relation): string
    {
        $relatedTable = $relation->getRelated()->getTable();

        return ($relatedTable === $relation->getParent()->getTable()) ? 'sortable_' . $relatedTable : $relatedTable;
    }

    /**
     * Read the allowlist properties ($sortable, $sortableAs) whatever their visibility is.
     * A protected property of another model is invisible from here and would silently be ignored.
     *
     * @return array|null
     */
    private function getSortableProperty(Model $model, string $property)
    {
        $reader = function () use ($property) {
            return property_exists($this, $property) ? $this->{$property} : null;
        };

        return $reader->call($model);
    }

    private function isSupportedRelation($relation): bool
    {
        return $relation instanceof HasOne
            || $relation instanceof MorphOne
            || $relation instanceof BelongsTo;
    }

    /**
     * Make sure the given name is a relation method of the model before it is called.
     * Without this check any public method without parameters (delete, restore, ...)
     * could be invoked through the "relation.column" sort syntax.
     */
    private function isSortableRelation(Model $model, string $name): bool
    {
        if ($name === '') {
            return false;
        }

        // Dynamic relations registered with Model::resolveRelationUsing()
        // (relationResolver() is missing or protected in older Laravel versions, so call it in the model scope)
        $resolver = function () use ($name) {
            if (method_exists($this, 'relationResolver')) {
                return $this->relationResolver(static::class, $name);
            }

            return static::$relationResolvers[static::class][$name] ?? null;
        };

        if ($resolver->call($model)) {
            return true;
        }

        if (! method_exists($model, $name) || method_exists(Model::class, $name)) {
            return false;
        }

        $method = new ReflectionMethod($model, $name);

        if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return false;
        }

        // Methods coming from framework traits, like SoftDeletes::restore()
        foreach (class_uses_recursive($model) as $trait) {
            if (Str::startsWith($trait, 'Illuminate\\') && method_exists($trait, $name)) {
                return false;
            }
        }

        $returnType = $method->getReturnType();

        if ($returnType instanceof ReflectionNamedType) {
            return ! $returnType->isBuiltin() && is_a($returnType->getName(), Relation::class, true);
        }

        // No return type or a union/intersection type, getRelation() and isSupportedRelation() check the result
        return true;
    }

    private function columnExists($model, $column): bool
    {
        if (! is_string($column) || $column === '') {
            return false;
        }

        $sortable = $this->getSortableProperty($model, 'sortable');

        if (! is_null($sortable)) {
            return in_array($column, (array) $sortable, true);
        }

        // Never allow sorting by hidden columns (password, tokens...) through the schema fallback,
        // the order of the results would leak information about their values.
        // Column names are case insensitive in the database, so compare them the same way.
        $lowerColumn = strtolower($column);

        if (in_array($lowerColumn, array_map('strtolower', $model->getHidden()), true)) {
            return false;
        }

        $visible = $model->getVisible();

        if (! empty($visible) && ! in_array($lowerColumn, array_map('strtolower', $visible), true)) {
            return false;
        }

        return Schema::connection($model->getConnectionName())->hasColumn($model->getTable(), $column);
    }

    /**
     * @param array|string $array
     *
     * @return array
     */
    private function formatToParameters($array): array
    {
        if (empty($array)) {
            return [];
        }

        $defaultDirection = config('sortable.default_direction', 'asc');

        if (is_string($array)) {
            return ['sort' => $array, 'direction' => $defaultDirection];
        }

        return (key($array) === 0)
                ? ['sort' => $array[0], 'direction' => $defaultDirection]
                : ['sort' => key($array), 'direction' => reset($array)];
    }

    /**
     * @param Builder  $query
     * @param string   $parentTable
     * @param string   $joinTable
     * @param \Closure $constraints
     *
     * @return Builder
     */
    private function formJoin($query, $parentTable, $joinTable, $constraints)
    {
        $joinType = config('sortable.join_type', 'leftJoin');

        if (! in_array($joinType, ['join', 'leftJoin', 'rightJoin'], true)) {
            $joinType = 'leftJoin';
        }

        $columns = $query->getQuery()->columns;

        if (empty($columns)) {
            $query->select($parentTable . '.*');
        } else {
            // Keep the existing selects (withCount, aliases...) but avoid the related table overriding the parent columns
            $query->getQuery()->columns = array_map(function ($column) use ($parentTable) {
                return $column === '*' ? $parentTable . '.*' : $column;
            }, $columns);
        }

        return $query->{$joinType}($joinTable, $constraints);
    }
}
