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
     * Sort by the column of the request when it is usable, the default columns are then added as tie-breakers.
     * Without a usable request, every default column is applied in order.
     *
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
        if (is_null($defaultParameters)) {
            $defaultParameters = $this->getDefaultSortable();
        }

        $defaultSortList = $this->formatToSortList($defaultParameters);

        $sort      = request()->input('sort');
        $direction = request()->input('direction');

        // Values merged by the default sorting of another list on the same page are not a user choice
        $merged = request()->attributes->get('sortable.merged');

        if (is_string($sort) && is_string($direction)
            && request()->filled(['sort', 'direction'])
            && $merged !== ['sort' => $sort, 'direction' => $direction]
            && $this->isRequestSortable($sort)) {
            try {
                $query = $this->queryOrderBuilder($query, ['sort' => $sort, 'direction' => $direction]);

                return $this->applyTieBreakers($query, $defaultSortList, $sort);
            } catch (SortableException $e) {
                // An unusable sort coming from the request (unsupported relation...) must not break the page,
                // relations are checked before anything is joined, so the query is untouched at this point
                // and the default sorting is applied instead
            }
        }

        if (empty($defaultSortList)) {
            return $query;
        }

        // The first default column is shown as the active one by the links
        if (config('sortable.allow_request_modification', true)) {
            request()->merge($defaultSortList[0]);
            request()->attributes->set('sortable.merged', $defaultSortList[0]);
        }

        foreach ($defaultSortList as $sortParameters) {
            $query = $this->queryOrderBuilder($query, $sortParameters);
        }

        return $query;
    }

    /**
     * The default columns keep a stable order between the rows having the same value in the requested column.
     * They are set by the developer but were not used with a request sort before, so an unusable one is skipped
     * instead of breaking the page.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, array{sort: mixed, direction: mixed}>  $defaultSortList
     * @return Builder<TModel>
     */
    protected function applyTieBreakers(Builder $query, array $defaultSortList, string $requestSort): Builder
    {
        foreach ($defaultSortList as $sortParameters) {
            if ($sortParameters['sort'] === $requestSort) {
                continue;
            }

            try {
                $query = $this->queryOrderBuilder($query, $sortParameters);
            } catch (SortableException $e) {
                continue;
            }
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

        list($relationPath, $column) = $explodeResult;

        return $this->isRelationPathAllowed($this->model, $relationPath, $column);
    }

    /**
     * Each relation of the path is checked against the model it belongs to: it is allowed when the rest of
     * the path ("company.name") or the relation itself ("company") is in that model's $sortable, or when
     * the model has no $sortable and it is a relation method. The column is checked when sorting.
     */
    protected function isRelationPathAllowed(Model $model, string $relationPath, string $column): bool
    {
        $separator = (string) config('sortable.relation_column_separator');
        $names     = explode($separator, $relationPath);
        $last      = count($names) - 1;

        foreach ($names as $index => $name) {
            $path     = implode($separator, array_merge(array_slice($names, $index), [$column]));
            $sortable = $this->getSortableProperty($model, 'sortable');

            if (! is_null($sortable)) {
                if (in_array($path, (array) $sortable, true)) {
                    return true;
                }

                if (! in_array($name, (array) $sortable, true)) {
                    return false;
                }
            } elseif (! $this->isSortableRelation($model, $name)) {
                return false;
            }

            if ($index === $last) {
                return true;
            }

            if (! $this->isSortableRelation($model, $name)) {
                return false;
            }

            try {
                $relation = $model->newModelQuery()->getRelation($name);
            } catch (BadMethodCallException|RelationNotFoundException $e) {
                return false;
            }

            if (! $this->isSupportedRelation($relation)) {
                return false;
            }

            $model = $relation->getRelated();
        }

        return false;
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
            list($relationPath, $column) = $explodeResult;

            // Every relation is checked before the first join, so an exception leaves the query untouched
            $joins = $this->resolveRelationPath($query, $relationPath);

            foreach ($joins as list($relation, $parentAlias, $relatedAlias)) {
                $query = $this->queryJoinBuilder($query, $relation, $parentAlias, $relatedAlias);
            }

            list($relation, , $table) = end($joins);
            $model = $relation->getRelated();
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
     * Resolve the relations of a path like "author.company", with the alias of the parent and of the related table.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return non-empty-array<int, array{0: BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>, 1: string, 2: string}>
     *
     * @throws SortableException
     */
    protected function resolveRelationPath(Builder $query, string $relationPath): array
    {
        $names       = explode((string) config('sortable.relation_column_separator'), $relationPath);
        $model       = $query->getModel();
        $parentAlias = $model->getTable();
        $joins       = [];

        foreach ($names as $depth => $name) {
            $isFirst = ($depth === 0);

            if (! $this->isSortableRelation($model, $name)) {
                throw new SortableException($name, 1);
            }

            try {
                $relation = $model->newModelQuery()->getRelation($name);
            } catch (BadMethodCallException|RelationNotFoundException $e) {
                throw new SortableException($name, 1, $e);
            }

            if (! $this->isSupportedRelation($relation)) {
                throw new SortableException($name, 2);
            }

            // The first relation keeps its table name, deeper ones get an alias of their path
            // so the same table can be joined more than once (parent.parent, author.company and company...)
            $relatedAlias = $isFirst
                ? $this->getRelatedTableAlias($relation)
                : 'sortable_' . implode('_', array_slice($names, 0, $depth + 1));

            $joins[] = [$relation, $parentAlias, $relatedAlias];

            $model       = $relation->getRelated();
            $parentAlias = $relatedAlias;
        }

        return $joins;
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
    protected function queryJoinBuilder(Builder $query, $relation, ?string $parentAlias = null, ?string $relatedAlias = null): Builder
    {
        $related      = $relation->getRelated();
        $relatedTable = $related->getTable();
        $relatedAlias = $relatedAlias ?? $this->getRelatedTableAlias($relation);
        $parentAlias  = $parentAlias ?? $relation->getParent()->getTable();

        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            $relatedKey = $relatedAlias . '.' . $relation->getForeignKeyName();
            $parentKey  = $parentAlias . '.' . $relation->getLocalKeyName();
        } elseif ($relation instanceof BelongsTo) {
            $relatedKey = $relatedAlias . '.' . $relation->getOwnerKeyName();
            $parentKey  = $parentAlias . '.' . $relation->getForeignKeyName();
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

        return $this->formJoin($query, $query->getModel()->getTable(), $joinTable, $constraints);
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
     * Default sorting as a list of columns: 'name', ['name', 'id'], ['name' => 'asc', 'id' => 'desc']...
     *
     * @param  array<int|string, string>|string|null  $array
     * @return array<int, array{sort: mixed, direction: mixed}>
     */
    protected function formatToSortList($array): array
    {
        if (empty($array)) {
            return [];
        }

        $defaultDirection = config('sortable.default_direction', 'asc');

        if (is_string($array)) {
            return [['sort' => $array, 'direction' => $defaultDirection]];
        }

        $list = [];

        foreach ((array) $array as $key => $value) {
            $list[] = is_int($key)
                ? ['sort' => $value, 'direction' => $defaultDirection]
                : ['sort' => $key, 'direction' => $value];
        }

        return $list;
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
