# Upgrade Guide

## From 3.1.0 to 3.1.1

3.1.1 is a security release, update as soon as possible. Check the points below if you sort by relations from the request.

- **Relations of a model without `$sortable` need a return type to be sorted from the request.** `public function author(): BelongsTo`. Before, on such models any public method without return type and without required parameters could be called through `?sort=method.column`. Relations without return type still work when listed in `$sortable` or used in the default sorting of your code.
- **Relations of a model without `$sortable` follow `$hidden` and `$visible`**, like its columns: a hidden relation can not be sorted from the request.
- **A listed name used as a column** (a table column, or a computed column with a custom method or a `$sortableAs` alias) is never called as a relation from the request.
- **Relations to a model on another connection are ignored from the request**, they can not be joined.
- **Relations after the first one must be listed.** `?sort=author.company.name` needs `'company'` (or `'company.name'`) in the `$sortable` of the `Author` model, or the whole path in the first model's `$sortable`. A model without `$sortable` no longer allows the next relation.
- **Request paths have at most 3 relations** by default, see the new `max_relation_depth` config.
- **The column of a relation path is checked from the request:** a relation name of the related model is ignored, and its custom `{column}Sortable()` methods and `$sortableAs` aliases are only used when the whole path is listed in `$sortable`.
- **`MorphTo` relations are not supported**, they produced an invalid join.
- **Two relations to the same table get their own join**, the second one is aliased with its name (`sortable_vendor`). An existing join of the same table on other keys (yours or another relation's) is no longer reused.
- **Only the selected columns of the parent table are qualified** when a relation is joined.
- **Attributes of `<x-sortablelink>` are no longer escaped twice.**
- **An invalid `default_direction` config value falls back to `asc`.**
- **`max_relation_depth` also applies to paths listed in `$sortable`.** Only `0` disables the limit, an invalid value uses `3`.
- **A column is no longer treated as a relation** when the model has an untyped method of the same name, e.g. a `status` column next to a `status()` helper.
- **Unusable relation paths are ignored instead of throwing**, e.g. a relation method throwing an exception. Relations of the default sorting in your code still throw a `SortableException` (`MorphTo` included) when they are the main sorting; as tie-breakers of a request sort they are skipped silently.
- **Custom `{column}Sortable()` methods get the table as third argument**: the alias of the joined table for a related model, the table of the model otherwise. Check methods that already have a third parameter with a default value.
- **Long aliases are hashed** (`sortable_{hash}`) to stay within the identifier limit of the database. When no alias can be used, a `SortableException` with code `3` is thrown and the query is left as it was.
- **Schema queries:** models without `$sortable` read the columns of their table once per request, as before, and now of the related tables too. Models with `$sortable` may also read them once per request, when a listed name is also a method of the model or when parent columns of the select must be qualified for a join.
- **Column names are used as written in the table** when `$sortable` is not defined: `?sort=NAME` orders by `name` instead of failing on PostgreSQL.
- **Custom `{column}Sortable()` methods of the default sorting are not tie-breakers** of a request sort, they may join the same tables as the requested column. They are still used when the default sorting applies.
- **A relation name listed in `$sortable` is skipped in the default sorting** (`default_first_column`, `sortable('author')`) instead of ordering by a column that does not exist.
- **The default sorting no longer overwrites the sort of another list** on the same page: it is merged into the request only when the request has no `sort`.
- **A default relation path whose column the related model can not sort is skipped** instead of joining without an order.
- **Custom `{column}Sortable()` methods that do not return the query** (written like a scope) keep the query instead of throwing a `TypeError`.
- **`@sortablelink` no longer strips the parentheses of its first argument** a second time, `@sortablelink(($column), 'Title')` works.
- **Long aliases of self-referencing relations are hashed** too.
- **The direction class** (`direction_anchor_class_prefix`) is only added for a valid direction, invalid icon config values no longer raise warnings.
- **Joins of sub queries (`joinSub`) are recognized with a table prefix**, a relation to the same table gets its own alias instead of an ambiguous column error.
- **An empty `relation_column_separator` config value falls back to `.`**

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
