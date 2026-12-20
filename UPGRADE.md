# Upgrade Guide

## From 3.1.0 to 3.1.1

3.1.1 is a security release, update as soon as possible. Check the points below if you sort by relations from the request.

- **Relations of a model without `$sortable` need a return type to be sorted from the request.** `public function author(): BelongsTo`. Before, any public method without parameters could be called through `?sort=method.column`. Relations without return type still work when listed in `$sortable` or used in the default sorting of your code.
- **Relations after the first one must be listed.** `?sort=author.company.name` needs `'company'` (or `'company.name'`) in the `$sortable` of the `Author` model, or the whole path in the first model's `$sortable`. A model without `$sortable` no longer allows the next relation.
- **Request paths have at most 3 relations** by default, see the new `max_relation_depth` config.
- **The column of a relation path is checked from the request:** a relation name of the related model is ignored, and its custom `{column}Sortable()` methods and `$sortableAs` aliases are only used when the whole path is listed in `$sortable`.
- **`MorphTo` relations are not supported**, they produced an invalid join.
- **Two relations to the same table get their own join**, the second one is aliased with its name (`sortable_vendor`). An existing join of the same table on other keys (yours or another relation's) is no longer reused.
- **Only the selected columns of the parent table are qualified** when a relation is joined.
- **Attributes of `<x-sortablelink>` are no longer escaped twice.**
- **An invalid `default_direction` config value falls back to `asc`.**

## From 3.0 to 3.1

No change is required for the documented usage. Check the points below if you relied on the old behavior.

- **Unusable sort values from the request are ignored.** A `sort` value that can not be used (an unsupported relation like `HasMany`, a relation name instead of a column, `a.b.c`...) no longer throws a `SortableException` or an SQL error, the default sorting is applied instead. An unsupported relation passed to `sortable()` in your own code still throws.
- **The sorting logic moved to `Akaunting\Sortable\Support\Sorter`.** The trait now only adds `scopeSortable()` to your models. Its private helpers (`columnExists()`, `parseParameters()`, `queryJoinBuilder()`...) are no longer part of the model: a method with the same name in your model does not change the sorting anymore, and does not break it either.
- **Custom `{column}Sortable()` methods may be protected or private.** They are still called with the query and the direction.
- **Relations can be sorted from the request.** `?sort=author.name` works when `author` or `author.name` is in `$sortable`, or when the model has no `$sortable`. The column is checked against the related model's `$sortable` (or its columns).
- **`$sortableAs` aliases can be sorted from the request.**
- **HTML attributes of `<x-sortablelink>`** (`class`, `rel`...) are added to the link.
- **Every default column is applied.** `sortable(['name' => 'asc', 'id' => 'desc'])` used only `name` before, now it orders by both. With a sort in the request, the default columns are added after it as tie-breakers, they were ignored before. Only the order of the rows with the same value in the requested column changes, but a relation in the defaults now adds its join to those queries too.
- **Nested relations** like `author.company.name` can be sorted. They were rejected before.

## 3.0.2 and 2.0.4

- The joined table of self-referencing relations (`parent`, `children`...) is aliased as `sortable_{table}`, the base table keeps its name. Custom `{column}Sortable()` methods using the old `parent_{table}` alias must be updated.
- `protected $sortable` of related models is respected, it was ignored before.
- Links only keep the query string of the current request, the request body (form fields) is no longer added to them.
- When `$sortable` is not defined and the model sets `$visible`, only the visible columns can be sorted.

## 3.0.1 and 2.0.3

- `&` in the generated links is rendered as `&amp;` (valid HTML, browsers behave the same). Update tests comparing the exact output.
- When `$sortable` is not defined, the `$hidden` columns of the model can no longer be sorted.

## From 2.x to 3.0

- PHP 8.2 and Laravel 10 or later are required. Stay on 2.x for Laravel 9, security fixes are released as 2.0.x.
