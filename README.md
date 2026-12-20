# Sortable behavior package for Laravel

![Downloads](https://img.shields.io/packagist/dt/akaunting/laravel-sortable)
![Tests](https://img.shields.io/github/actions/workflow/status/akaunting/laravel-sortable/tests.yml?label=tests)
[![StyleCI](https://github.styleci.io/repos/442271942/shield?style=flat&branch=master)](https://styleci.io/repos/442271942)
[![License](https://img.shields.io/github/license/akaunting/laravel-sortable)](LICENSE.md)

This package allows you to add sortable behavior to `models` and `views`. It ships with a trait where you can set the sortable fields and a blade directive to generate table headers automatically.

## Getting Started

### 1. Install

Run the following command:

```bash
composer require akaunting/laravel-sortable
```

### 2. Publish

Publish configuration

```bash
php artisan vendor:publish --tag=sortable
```

### 3. Configure

You can change the column sorting settings of your app from `config/sortable.php` file

| Option | Default | Description |
|---|---|---|
| `types` | alpha, amount, numeric | Icon of the sorted column when it is listed, e.g. `name` gets `fa fa-sort-alpha-asc` |
| `icons.enabled` | `true` | Show an icon next to the link title |
| `icons.wrapper` | `<i class="{icon}"></i>` | HTML of the icon, `{icon}` is replaced with the icon class |
| `icons.default` | `fa fa-sort` | Icon of the sorted column when it is not listed in `types` |
| `icons.sortable` | `fa fa-sort` | Icon of the columns the list is not sorted by, `null` for no icon |
| `icons.clickable` | `false` | Put the icon inside the link |
| `icons.prefix` / `icons.suffix` | `&nbsp;` / empty | HTML added before / after the icon |
| `icons.asc_suffix` / `icons.desc_suffix` | `-asc` / `-desc` | Added to the icon class of the sorted column |
| `anchor_class` | `null` | Class of every link |
| `active_anchor_class` | `null` | Class of the link of the sorted column |
| `direction_anchor_class_prefix` | `null` | Class of the link of the sorted column, followed by `icons.asc_suffix` or `icons.desc_suffix`, e.g. `sort` gives `sort-asc` |
| `relation_column_separator` | `.` | Separator of `relation.column` |
| `formatting_function` | `ucfirst` | Function (any callable name) applied to the column name used as title, `null` to turn it off |
| `format_custom_titles` | `true` | Apply `formatting_function` to the titles you pass too |
| `inject_title_as` | `null` | Query parameter name to add the title of the sorted column to the request |
| `allow_request_modification` | `true` | Add the default sorting to the request, so the links show it on the first load |
| `default_direction` | `asc` | Direction when only a column is given, e.g. `sortable('id')` |
| `default_direction_unsorted` | `asc` | Direction of the links of the columns the list is not sorted by |
| `default_first_column` | `false` | Sort by the first column of `$sortable` when no sorting is requested |
| `join_type` | `leftJoin` | Join used for relation sorting: `join`, `leftJoin` or `rightJoin` |
| `max_relation_depth` | `3` | Maximum number of relations in a sort path coming from the request, `0` for no limit |

Columns of the table can be sorted when a model has no `$sortable`, except the `$hidden` ones (and the ones missing from `$visible` when it is set). The table's columns are read from the database once per request; models with `$sortable` may read them too to tell columns and relations apart when joining.

## Usage

All you have to do is use the `Sortable` trait inside your model and define the `$sortable` fields.

```php
use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

class Post extends Model
{
    use Sortable;
    ...

    public $sortable = [
        'id',
        'title',
        'author',
        'created_at',
    ];
    ...
}
```

If you don't define the `$sortable` array, the columns of the table are read from the database (once per request). In that case the columns listed in the model's `$hidden` array (`password`, `remember_token` etc.) can never be used for sorting. Defining `$sortable` is still the recommended and safest way.

### Scope

The trait adds a `sortable` scope to the model so you can use it just before `paginate`:

```php
public function index()
{
    $posts = Post::query()->sortable()->paginate(10);

    return view('posts.index')->with(['posts' => $posts]);
}
```

You can set also default sorting field which will be applied when URL is empty.

```php
$posts = $post->sortable(['title'])->paginate(10); // $post->orderBy('posts.title', 'asc')

$posts = $post->sortable(['title' => 'desc'])->paginate(10); // $post->orderBy('posts.title', 'desc')
```

Several columns can be given, they are applied in order:

```php
$posts = $post->sortable(['published_at' => 'desc', 'title'])->paginate(10);
// $post->orderBy('posts.published_at', 'desc')->orderBy('posts.title', 'asc')
```

When the user sorts by a column with a link, that column comes first and the default columns are kept as tie-breakers, so the rows with the same value keep a stable order between pages (default columns with a custom `{column}Sortable()` method are not used as tie-breakers):

```php
// ?sort=author.name&direction=asc
$posts = $post->sortable(['published_at' => 'desc', 'id' => 'desc'])->paginate(10);
// order by authors.name asc, posts.published_at desc, posts.id desc
```

### Blade Directive

There is also a `blade` directive for you to create sortable links in your views:

```blade
@sortablelink('title', trans('general.title'), ['parameter' => 'smile'],  ['rel' => 'nofollow'])
```

The *first* parameter is the column in database. The *second* one is displayed inside the anchor tag. The *third* one is an `array()`, and it sets the default (GET) query string. The *fourth* one is also an `array()` for additional anchor-tag attributes. You can use a custom URL as 'href' attribute in the fourth parameter, which will append the query string.

Only the first parameter is required.

The generated `href`, `class` and the extra attributes are HTML escaped (so `&` in the query string is rendered as `&amp;`), attribute names that are not valid are dropped and `javascript:`, `vbscript:` or `data:` URLs are ignored for the `href` attribute.

Examples:

```blade
@sortablelink('title')
@sortablelink('title', trans('general.title'))
@sortablelink('title', trans('general.title'), ['filter' => 'active, visible'])
@sortablelink('title', trans('general.title'), ['filter' => 'active, visible'], ['class' => 'btn btn-success', 'rel' => 'nofollow', 'href' => route('posts.index')])
```

#### Icon Set

You can use any icon set you want. Just change the `icons.wrapper` from the config file accordingly. By default, it uses Font Awesome.

The links drop the `page` query parameter, so a new sorting starts from the first page. A paginator with another page name (`paginate(10, ['*'], 'posts_page')`) keeps its page, remove it from the request query if needed.

### Blade Component

Same as the directive, there is also a `blade` component for you to create sortable links in your views:

```html
<x-sortablelink column="title" title="{{ trans('general.title') }}" :query="['parameter' => 'smile']"  :arguments="['rel' => 'nofollow']" />
```

### Sorting Relationships

The package supports `HasOne`, `MorphOne` and `BelongsTo` relational sorting (not `MorphTo`, its related model depends on each row). Only real relation methods of the model are accepted, other methods are never called through the `relation.column` syntax:

```php
class Post extends Model
{
    use Sortable;
    ...

    protected $fillable = [
        'title',
        'author_id',
        'body',
    ];

    public $sortable = [
        'id',
        'title',
        'author',       // allows sorting by any sortable column of the Author model
        // 'author.name', // or allow only this column of the relation
        'created_at',
        'updated_at',
    ];

    /**
    * Get the author of the post.
    */
    public function author()
    {
        return $this->belongsTo(\App\Models\Author::class);
    }
    ...
}
```

The column itself is checked against the related model: it must be in the `$sortable` array of `Author`, or a non-hidden column of its table when `$sortable` is not defined there, and not a relation name. A custom `{column}Sortable()` method or a `$sortableAs` alias of the related model is only used from the request when the whole path (`'author.name'`) is listed.

When the parent model doesn't define `$sortable`, its relations can be sorted from the request the same way, but only the ones declaring their return type, so no other method of the model is ever called:

```php
public function author(): BelongsTo
{
    return $this->belongsTo(Author::class);
}
```

Relations without return type still work when they are listed in `$sortable`, or in the default sorting given to `sortable()` in your code.

And you can use the relation in views:

```blade
// resources/views/posts/index.blade.php

@sortablelink('title', trans('general.title'))
@sortablelink('author.name', trans('general.author'))
```

Relations can be nested, each step must be a `HasOne`, `MorphOne` or `BelongsTo` relation:

```blade
@sortablelink('author.company.name', trans('general.company'))
@sortablelink('author.company.country.name', trans('general.country'))
```

Every relation of the path is checked against the model it belongs to: `company` must be listed in the `$sortable` of `Author` (`'company'` or `'company.name'`), and `name` must be allowed by the `Company` model. Only the first relation can rely on a model without `$sortable`, so an allowed relation never opens every model reachable from it. Listing the whole path (`'author.company.name'`) in `Post::$sortable` allows only that path, the column must still be allowed by the `Company` model. Paths coming from the request have at most `max_relation_depth` relations (3 by default), listed paths included; the default sorting given in your code has no limit.

The tables joined after the first relation are aliased with their path, e.g. `sortable_author_company`. When two relations point to the same table (`customer` and `vendor` both to `contacts`), the relation joined later is aliased with its name, e.g. `sortable_vendor`. If that alias is used too, a unique `sortable_{hash}` alias is picked.

Sort values coming from the request that can't be used (unknown or unsupported relations, columns that are not allowed...) are ignored and the default sorting is applied.

> **Note**: In case there is a self-referencing model (like comments, categories etc.); the joined table will be aliased with the `sortable_` prefix (e.g. `sortable_categories`), the base table keeps its name so global scopes still apply to it. `MorphOne` joins only match the parent's morph type and soft deleted related rows are not joined.

> **Note**: Relation sorting adds a join to your query, keep these in mind:
> - Qualify the columns of your own `where`, `select` and `orderBy` calls (`posts.status` instead of `status`), the joined table may have a column with the same name.
> - Call `select()` and your own `join()` before `sortable()`.
> - The constraints of a `HasOne` relation (`where`, `latestOfMany()`) and the global scopes of the related model are not applied to the join, only its keys, the morph type and soft deletes are.
> - `distinct()` and `groupBy()` queries may be rejected by PostgreSQL and MySQL (`ONLY_FULL_GROUP_BY`) as the ordered column is not selected.
> - `cursorPaginate()` can not be used with relation sorting, the cursor needs the ordered column on the model.

### Advanced Relation

You can also extend the relation sorting feature by creating a function with `Sortable` suffix. There you're free to write your own queries and apply `orderBy()` manually:

```php
class User extends Model
{
    use Sortable;
    ...

    public $sortable = [
        'name',
        'address',
    ];

    public function addressSortable($query, $direction)
    {
        return $query->join('user_details', 'users.id', '=', 'user_details.user_id')
                    ->orderBy('address', $direction)
                    ->select('users.*');
    }
    ...
```

The usage in `controller` and `view` remains the same.

When the method belongs to a related model (`?sort=detail.address`), it gets the alias of the joined table as third argument, use it instead of the table name:

```php
public function addressSortable($query, $direction, $table = null)
{
    return $query->orderBy(($table ?? $this->getTable()) . '.address', $direction);
}
```

### Aliasing

You can declare the `$sortableAs` array in your model and use it to alias (bypass column exists check), and ignore prefixing with table:

```php
public $sortableAs = [
    'nick_name',
];
```

In controller

```php
$users = $user->select(['name as nick_name'])->sortable(['nick_name'])->paginate(10);
```

In view

```blade
@sortablelink('nick_name', 'nick')
```

It's very useful when you want to sort results using [`withCount()`](https://laravel.com/docs/eloquent-relationships#counting-related-models):

```php
public $sortableAs = [
    'comments_count',
];

$posts = Post::withCount('comments')->sortable()->paginate(10);
```

```blade
@sortablelink('comments_count', trans('general.comments'))
```

## Changelog

Please see [Releases](../../releases) for more information what has changed recently, and [UPGRADE](UPGRADE.md) when moving to a new version.

## Contributing

Pull requests are more than welcome. You must follow the PSR coding standards.

## Security

Please review [our security policy](https://github.com/akaunting/laravel-sortable/security/policy) on how to report security vulnerabilities.

## Credits

- [Denis Duliçi](https://github.com/denisdulici)
- [Cüneyt Şentürk](https://github.com/cuneytsenturk)
- [Martin Kiesel](https://github.com/Kyslik)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [LICENSE](LICENSE.md) for more information.
