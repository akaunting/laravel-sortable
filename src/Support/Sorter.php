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
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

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
     * Check a "relation.column" path coming from the request, relation by relation:
     * - the whole remaining path ("company.name") listed in the $sortable of the current model allows it,
     *   custom methods and $sortableAs aliases of the related model included
     * - otherwise the relation must be listed in the $sortable of the model it belongs to ("company"),
     *   only the first relation may use the schema fallback (no $sortable), and only when its method declares
     *   a Relation return type, so no other method of the model is ever called from the request
     * - the column must then be a real column of the related model (not hidden, not a relation)
     */
    protected function isRelationPathAllowed(Model $model, string $relationPath, string $column): bool
    {
        $separator = $this->getSeparator();
        $names     = explode($separator, $relationPath);
        $maxDepth  = (int) config('sortable.max_relation_depth', 3);

        if ($maxDepth > 0 && count($names) > $maxDepth) {
            return false;
        }

        $explicit = false;

        foreach ($names as $index => $name) {
            $sortable = $this->getSortableProperty($model, 'sortable');

            if (! $explicit && ! is_null($sortable)) {
                $path     = implode($separator, array_merge(array_slice($names, $index), [$column]));
                $explicit = in_array($path, (array) $sortable, true);
            }

            if (! $explicit) {
                if (! is_null($sortable)) {
                    if (! in_array($name, (array) $sortable, true)) {
                        return false;
                    }
                } elseif ($index > 0 || ! $this->isTypedRelation($model, $name)) {
                    return false;
                }
            }

            $relation = $this->resolveRequestRelation($model, $name);

            if (is_null($relation)) {
                return false;
            }

            $model = $relation->getRelated();
        }

        if ($explicit) {
            return true;
        }

        // Custom methods and aliases of the related model expect a specific query, they need the explicit path
        return ! $this->hasCustomSortMethod($model, $column)
            && ! in_array($column, (array) $this->getSortableProperty($model, 'sortableAs'), true)
            && ! $this->isSortableRelation($model, $column)
            && $this->columnExists($model, $column);
    }

    /**
     * Resolve a relation for a request check, any error of the method only means it can not be used.
     *
     * @return BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>|null
     */
    protected function resolveRequestRelation(Model $model, string $name)
    {
        if (! $this->isSortableRelation($model, $name)) {
            return null;
        }

        try {
            $relation = $model->newModelQuery()->getRelation($name);
        } catch (Throwable $e) {
            return null;
        }

        return $this->isSupportedRelation($relation) ? $relation : null;
    }

    /**
     * A dynamic relation, or a method declaring a Relation return type (a union of relations included).
     */
    protected function isTypedRelation(Model $model, string $name): bool
    {
        if (! $this->isSortableRelation($model, $name)) {
            return false;
        }

        if (! method_exists($model, $name)) {
            // Dynamic relation registered with Model::resolveRelationUsing()
            return true;
        }

        $returnType = (new ReflectionMethod($model, $name))->getReturnType();
        $types      = ($returnType instanceof ReflectionUnionType) ? $returnType->getTypes() : [$returnType];

        foreach ($types as $type) {
            if (! $type instanceof ReflectionNamedType || $type->isBuiltin() || ! is_a($type->getName(), Relation::class, true)) {
                return false;
            }
        }

        return true;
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
                return [$sortBy => $this->getDefaultDirection()];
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

            $table = $query->getModel()->getTable();

            foreach ($joins as list($relation, , $relatedAlias, $fallbackAlias)) {
                // The alias actually used (an existing join of another relation to the same table takes the fallback)
                $table = $this->joinRelation($query, $relation, $table, $relatedAlias, $fallbackAlias);
            }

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
     * @return non-empty-array<int, array{0: BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>, 1: string, 2: string, 3: string}>
     *
     * @throws SortableException
     */
    protected function resolveRelationPath(Builder $query, string $relationPath): array
    {
        $names       = explode($this->getSeparator(), $relationPath);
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
            // so the same table can be joined more than once (parent.parent, author.company and company...).
            // The fallback is used when another relation already joined the table under that name.
            $pathAlias    = $this->getPathAlias(array_slice($names, 0, $depth + 1));
            $relatedAlias = $isFirst ? $this->getRelatedTableAlias($relation) : $pathAlias;

            $joins[] = [$relation, $parentAlias, $relatedAlias, $pathAlias];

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
            $direction = $this->getDefaultDirection();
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
        $relatedAlias = $relatedAlias ?? $this->getRelatedTableAlias($relation);

        $this->joinRelation($query, $relation, $parentAlias ?? $relation->getParent()->getTable(), $relatedAlias, $relatedAlias);

        return $query;
    }

    /**
     * Join the related table and return the alias it is available under. A join of the same table on the same keys
     * (sortable() called twice, or the app's own join) is reused, a join of the same table for another relation
     * (customer and vendor both pointing to contacts) makes the related table use the fallback alias.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>  $relation
     *
     * @throws SortableException
     */
    protected function joinRelation(Builder $query, $relation, string $parentAlias, string $relatedAlias, string $fallbackAlias): string
    {
        foreach (array_unique([$relatedAlias, $fallbackAlias]) as $alias) {
            list($joinTable, $parentKey, $relatedKey) = $this->describeJoin($relation, $parentAlias, $alias);

            $existing = $this->findJoin($query, $joinTable);

            if (is_null($existing)) {
                $this->addJoin($query, $relation, $joinTable, $alias, $parentKey, $relatedKey);

                return $alias;
            }

            if ($this->joinHasKeys($existing, $parentKey, $relatedKey)) {
                return $alias;
            }
        }

        throw new SortableException();
    }

    /**
     * @param  BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>  $relation
     * @return array{0: string, 1: string, 2: string}
     *
     * @throws SortableException
     */
    protected function describeJoin($relation, string $parentAlias, string $alias): array
    {
        $relatedTable = $relation->getRelated()->getTable();

        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            $relatedKey = $alias . '.' . $relation->getForeignKeyName();
            $parentKey  = $parentAlias . '.' . $relation->getLocalKeyName();
        } elseif ($relation instanceof BelongsTo) {
            $relatedKey = $alias . '.' . $relation->getOwnerKeyName();
            $parentKey  = $parentAlias . '.' . $relation->getForeignKeyName();
        } else {
            throw new SortableException(get_class($relation), 2);
        }

        $joinTable = ($alias === $relatedTable) ? $relatedTable : $relatedTable . ' as ' . $alias;

        return [$joinTable, $parentKey, $relatedKey];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    protected function findJoin(Builder $query, string $joinTable): ?JoinClause
    {
        foreach ((array) $query->getQuery()->joins as $join) {
            if ($join instanceof JoinClause && $join->table === $joinTable) {
                return $join;
            }
        }

        return null;
    }

    protected function joinHasKeys(JoinClause $join, string $parentKey, string $relatedKey): bool
    {
        foreach ($join->wheres as $where) {
            if (($where['type'] ?? null) !== 'Column') {
                continue;
            }

            $keys = [$where['first'] ?? null, $where['second'] ?? null];

            if ($keys === [$parentKey, $relatedKey] || $keys === [$relatedKey, $parentKey]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  BelongsTo<Model, Model>|HasOne<Model, Model>|MorphOne<Model, Model>  $relation
     */
    protected function addJoin(Builder $query, $relation, string $joinTable, string $alias, string $parentKey, string $relatedKey): void
    {
        $related = $relation->getRelated();

        $constraints = function (JoinClause $join) use ($relation, $related, $alias, $parentKey, $relatedKey) {
            $join->on($parentKey, '=', $relatedKey);

            // Only join the morph type of the parent, not the rows of other models with the same id
            if ($relation instanceof MorphOne) {
                $join->where($alias . '.' . $relation->getMorphType(), '=', $relation->getMorphClass());
            }

            // Soft deleted related rows must not affect the order or duplicate the parent rows
            if (method_exists($related, 'getDeletedAtColumn')) {
                $join->whereNull($alias . '.' . $related->getDeletedAtColumn());
            }
        };

        $this->formJoin($query, $query->getModel()->getTable(), $joinTable, $constraints);
    }

    /**
     * Alias of the tables joined after the first relation, hashed when it would be too long for the database
     * (64 characters for MySQL, 63 for PostgreSQL).
     *
     * @param  array<int, string>  $names
     */
    protected function getPathAlias(array $names): string
    {
        $alias = 'sortable_' . implode('_', $names);

        return (strlen($alias) > 60) ? 'sortable_' . substr(md5(implode('.', $names)), 0, 16) : $alias;
    }

    protected function getSeparator(): string
    {
        $separator = (string) config('sortable.relation_column_separator', '.');

        return ($separator === '') ? '.' : $separator;
    }

    /**
     * @return 'asc'|'desc'
     */
    protected function getDefaultDirection(): string
    {
        return (strtolower((string) config('sortable.default_direction', 'asc')) === 'desc') ? 'desc' : 'asc';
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
        // MorphTo extends BelongsTo but its related model is only known per row
        return $relation instanceof HasOne
            || $relation instanceof MorphOne
            || ($relation instanceof BelongsTo && ! $relation instanceof MorphTo);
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

        $defaultDirection = $this->getDefaultDirection();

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
            // plain columns of the parent table are qualified as they would be ambiguous once the table is joined
            // (columns of tables the app joined itself are left alone)
            $parentColumns = $this->getTableColumns($query->getModel());

            $query->getQuery()->columns = array_map(function ($column) use ($parentTable, $parentColumns) {
                if ($column === '*') {
                    return $parentTable . '.*';
                }

                if (is_string($column) && preg_match('/^[A-Za-z0-9_]+$/', $column)
                    && in_array(strtolower($column), $parentColumns, true)) {
                    return $parentTable . '.' . $column;
                }

                return $column;
            }, $columns);
        }

        return $query->{$joinType}($joinTable, $constraints);
    }
}
