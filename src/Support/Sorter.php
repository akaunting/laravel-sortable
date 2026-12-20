<?php

namespace Akaunting\Sortable\Support;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Traits\Sortable;
use BadMethodCallException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\RelationNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Applies the sorting of the Sortable trait to a query.
 *
 * The logic lives here instead of the trait, so the models using the trait only get the
 * scopeSortable() method and none of the package's helpers can collide with their own methods.
 */
class Sorter
{
    /**
     * @var Model
     */
    protected $model;

    public function __construct(Model $model)
    {
        $this->model = $model;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int|string, string>|string|null  $defaultParameters
     * @return Builder<TModel>
     *
     * @throws SortableException
     */
    public function apply(Builder $query, $defaultParameters = null): Builder
    {
        $sort      = request()->input('sort');
        $direction = request()->input('direction');

        // Values merged by the default sorting of another list on the same page are not a user choice
        $merged = request()->attributes->get('sortable.merged');

        if (is_string($sort) && is_string($direction)
            && request()->filled(['sort', 'direction'])
            && $merged !== ['sort' => $sort, 'direction' => $direction]
            && $this->isRequestSortable($sort)) {
            try {
                return $this->queryOrderBuilder($query, ['sort' => $sort, 'direction' => $direction]);
            } catch (SortableException $e) {
                // An unusable sort coming from the request (unsupported relation...) must not break the page,
                // the query is untouched at this point so the default sorting is applied instead
            }
        }

        if (is_null($defaultParameters)) {
            $defaultParameters = $this->getDefaultSortable();
        }

        if (! is_null($defaultParameters)) {
            $defaultSortArray = $this->formatToParameters($defaultParameters);

            if (config('sortable.allow_request_modification', true) && ! empty($defaultSortArray)) {
                request()->merge($defaultSortArray);
                request()->attributes->set('sortable.merged', $defaultSortArray);
            }

            return $this->queryOrderBuilder($query, $defaultSortArray);
        }

        return $query;
    }

    /**
     * Check the sort value coming from the request against the model before it is used.
     *
     * Accepted values:
     * - a column of $sortable, or of the table when $sortable is not defined (hidden columns excluded)
     * - an alias of $sortableAs
     * - "relation.column" when "relation" or "relation.column" is in $sortable, or when $sortable is not defined
     *   and "relation" is a relation method. The column is then checked against the related model.
     */
    protected function isRequestSortable(string $sort): bool
    {
        if (in_array($sort, (array) $this->getSortableProperty($this->model, 'sortableAs'), true)) {
            return true;
        }

        try {
            $explodeResult = SortableLink::explodeSortParameter($sort);
        } catch (SortableException $e) {
            return false;
        }

        if (empty($explodeResult)) {
            if (! $this->columnExists($this->model, $sort)) {
                return false;
            }

            // A custom {column}Sortable method decides itself how to sort
            if ($this->hasCustomSortMethod($this->model, $sort)) {
                return true;
            }

            // A relation name is not a column, ordering by it would only end with an SQL error
            return ! $this->isSortableRelation($this->model, $sort);
        }

        list($relationName, $column) = $explodeResult;

        if ($relationName === '' || $column === '') {
            return false;
        }

        $sortable = $this->getSortableProperty($this->model, 'sortable');

        if (! is_null($sortable)) {
            return in_array($sort, (array) $sortable, true) || in_array($relationName, (array) $sortable, true);
        }

        return $this->isSortableRelation($this->model, $relationName);
    }

    /**
     * Returns the first element of defined sortable columns from the Model
     *
     * @return array<string, string>|null
     */
    protected function getDefaultSortable(): ?array
    {
        if (config('sortable.default_first_column', false)) {
            $sortBy = Arr::first((array) $this->getSortableProperty($this->model, 'sortable'));

            if (is_string($sortBy)) {
                return [$sortBy => config('sortable.default_direction', 'asc')];
            }
        }

        return null;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $sortParameters
     * @return Builder<TModel>
     *
     * @throws SortableException
     */
    protected function queryOrderBuilder(Builder $query, array $sortParameters): Builder
    {
        $model = $this->model;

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

        if ($this->hasCustomSortMethod($model, $column)) {
            return $this->callCustomSortMethod($model, $column, $query, $direction);
        }

        if (in_array($column, (array) $this->getSortableProperty($model, 'sortableAs'), true)) {
            $query = $query->orderBy($column, $direction);
        } elseif ($this->columnExists($model, $column)) {
            $query = $query->orderBy($table . '.' . $column, $direction);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string|null, 1: string|null}
     */
    protected function parseParameters(array $parameters): array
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
     * A {column}Sortable method of the model decides itself how to sort, the package's own
     * methods (scopeSortable...) must never be reached through a column name.
     */
    protected function hasCustomSortMethod(Model $model, string $column): bool
    {
        $method = Str::camel($column) . 'Sortable';

        return method_exists($model, $method) && ! method_exists(Sortable::class, $method);
    }

    /**
     * The custom method is called in the model's scope, so it may be protected or private.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function callCustomSortMethod(Model $model, string $column, Builder $query, ?string $direction): Builder
    {
        $method = Str::camel($column) . 'Sortable';

        $caller = function () use ($method, $query, $direction) {
            return $this->{$method}($query, $direction);
        };

        return $caller->call($model);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>  $relation
     * @return Builder<TModel>
     *
     * @throws SortableException
     */
    protected function queryJoinBuilder(Builder $query, $relation): Builder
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

        // sortable() called more than once must not join the same table twice
        foreach ((array) $query->getQuery()->joins as $join) {
            if ($join->table === $joinTable) {
                return $query;
            }
        }

        $constraints = function (JoinClause $join) use ($relation, $related, $relatedAlias, $parentKey, $relatedKey) {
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
     *
     * @param  Relation<Model, Model, mixed>  $relation
     */
    protected function getRelatedTableAlias(Relation $relation): string
    {
        $relatedTable = $relation->getRelated()->getTable();

        return ($relatedTable === $relation->getParent()->getTable()) ? 'sortable_' . $relatedTable : $relatedTable;
    }

    /**
     * Read the allowlist properties ($sortable, $sortableAs) whatever their visibility is.
     * A protected property is invisible from here and would silently be ignored.
     *
     * @return array<int|string, mixed>|string|null
     */
    protected function getSortableProperty(Model $model, string $property)
    {
        $reader = function () use ($property) {
            return property_exists($this, $property) ? $this->{$property} : null;
        };

        return $reader->call($model);
    }

    /**
     * @param  mixed  $relation
     *
     * @phpstan-assert-if-true BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model> $relation
     */
    protected function isSupportedRelation($relation): bool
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
    protected function isSortableRelation(Model $model, string $name): bool
    {
        if ($name === '') {
            return false;
        }

        // Dynamic relations registered with Model::resolveRelationUsing()
        // (relationResolver() is not public on every supported Laravel version, so call it in the model scope)
        $resolver = function () use ($name) {
            if (method_exists($this, 'relationResolver')) {
                return $this->relationResolver(static::class, $name);
            }

            // The closure runs in the model's scope
            return static::$relationResolvers[static::class][$name] ?? null; // @phpstan-ignore staticProperty.notFound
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

    protected function columnExists(Model $model, string $column): bool
    {
        if ($column === '') {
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

        return in_array($lowerColumn, $this->getTableColumns($model), true);
    }

    /**
     * Lowercase column names of the model's table, read from the schema once per request.
     *
     * @return array<int, string>
     */
    protected function getTableColumns(Model $model): array
    {
        $connection = $model->getConnection()->getName();
        $key = 'sortable.columns.' . $connection . '.' . $model->getTable();

        $columns = request()->attributes->get($key);

        if (! is_array($columns)) {
            $columns = array_map('strtolower', Schema::connection($connection)->getColumnListing($model->getTable()));

            request()->attributes->set($key, $columns);
        }

        return $columns;
    }

    /**
     * @param  array<int|string, string>|string  $array
     * @return array<string, mixed>
     */
    protected function formatToParameters($array): array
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
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function formJoin(Builder $query, string $parentTable, string $joinTable, Closure $constraints): Builder
    {
        $joinType = config('sortable.join_type', 'leftJoin');

        if (! in_array($joinType, ['join', 'leftJoin', 'rightJoin'], true)) {
            $joinType = 'leftJoin';
        }

        $columns = $query->getQuery()->columns;

        if (empty($columns)) {
            $query->select($parentTable . '.*');
        } else {
            // Keep the existing selects (withCount, aliases...) but avoid the related table overriding the parent columns,
            // plain column names are qualified as they would be ambiguous once the table is joined
            $query->getQuery()->columns = array_map(function ($column) use ($parentTable) {
                if ($column === '*') {
                    return $parentTable . '.*';
                }

                if (is_string($column) && preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                    return $parentTable . '.' . $column;
                }

                return $column;
            }, $columns);
        }

        return $query->{$joinType}($joinTable, $constraints);
    }
}
