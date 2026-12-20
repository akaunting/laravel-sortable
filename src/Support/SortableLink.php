<?php

namespace Akaunting\Sortable\Support;

use Akaunting\Sortable\Exceptions\SortableException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class SortableLink
{
    /**
     * @param  array<int, mixed>  $parameters  column, title, query parameters, anchor attributes
     *
     * @throws SortableException
     */
    public static function render(array $parameters): string
    {
        list($sortColumn, $sortParameter, $title, $queryParameters, $anchorAttributes) = self::parseParameters($parameters);

        $title = self::applyFormatting($title, $sortColumn);

        if ($mergeTitleAs = config('sortable.inject_title_as')) {
            request()->merge([$mergeTitleAs => $title]);
        }

        list($icon, $direction) = self::getDirectionAndIcon($sortColumn, $sortParameter);

        $trailingTag = self::getTrailingTag($icon);

        $anchorClass = self::getAnchorClass($sortParameter, $anchorAttributes);

        $anchorAttributesString = self::buildAnchorAttributesString($anchorAttributes);

        $queryString = self::buildQueryString($queryParameters, $sortParameter, $direction);

        $url = self::buildUrl($queryString, $anchorAttributes);

        return '<a' . $anchorClass . ' href="' . e($url) . '"' . $anchorAttributesString . '>' . e($title) . $trailingTag;
    }

    /**
     * @param  array<int, mixed>  $parameters
     * @return array{0: string, 1: string, 2: mixed, 3: array<string, mixed>, 4: array<string, mixed>}
     *
     * @throws SortableException
     */
    public static function parseParameters(array $parameters): array
    {
        //TODO: let 2nd parameter be both title, or default query parameters
        //TODO: needs some checks before determining $title
        $explodeResult    = self::explodeSortParameter($parameters[0]);
        $sortColumn       = (empty($explodeResult)) ? $parameters[0] : $explodeResult[1];
        $title            = (count($parameters) === 1) ? null : $parameters[1];
        $queryParameters  = (isset($parameters[2]) && is_array($parameters[2])) ? $parameters[2] : [];
        $anchorAttributes = (isset($parameters[3]) && is_array($parameters[3])) ? $parameters[3] : [];

        return [$sortColumn, $parameters[0], $title, $queryParameters, $anchorAttributes];
    }

    /**
     * Separator of "relation.column", "." when the config value is not usable.
     */
    public static function getRelationSeparator(): string
    {
        $separator = config('sortable.relation_column_separator', '.');

        return (is_string($separator) && $separator !== '') ? $separator : '.';
    }

    /**
     * Explodes parameter if possible and returns array [relation, column], the relation may be
     * a path of nested relations ("author.company.name" gives ["author.company", "name"]).
     * Empty array is returned if explode could not run eg: separator was not found.
     *
     * @return array<int, string>
     *
     * @throws SortableException
     */
    public static function explodeSortParameter(string $parameter): array
    {
        $separator = self::getRelationSeparator();

        if (Str::contains($parameter, $separator)) {
            $parts = explode($separator, $parameter);

            if (in_array('', $parts, true)) {
                throw new SortableException();
            }

            $column = array_pop($parts);

            return [implode($separator, $parts), $column];
        }

        return [];
    }

    /**
     * @param string|Htmlable|null $title
     *
     * @return string|Htmlable
     */
    private static function applyFormatting($title, string $sortColumn)
    {
        if ($title instanceof Htmlable) {
            return $title;
        }

        // Format column names, and custom titles only when enabled
        $shouldFormat = ($title === null) || config('sortable.format_custom_titles');
        $title        = ($title === null) ? $sortColumn : (string) $title;

        $formatting_function = config('sortable.formatting_function');

        if ($shouldFormat && ! is_null($formatting_function) && is_callable($formatting_function)) {
            $title = call_user_func($formatting_function, $title);
        }

        // Clear special chars, the title is escaped again when the link is rendered.
        // Done for every title so an already escaped one (Blade component attribute) is not escaped twice.
        return htmlspecialchars_decode((string) $title, ENT_QUOTES);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function getDirectionAndIcon(string $sortColumn, string $sortParameter): array
    {
        $icon = self::selectIcon($sortColumn);

        $sort = request()->input('sort');
        $dir  = self::getRequestDirection();

        if (($sort === $sortParameter) && in_array($dir, ['asc', 'desc'], true)) {
            $icon .= ($dir === 'asc')
                            ? config('sortable.icons.asc_suffix')
                            : config('sortable.icons.desc_suffix');

            $direction = ($dir === 'desc') ? 'asc' : 'desc';
        } else {
            $icon      = config('sortable.icons.sortable');
            $direction = config('sortable.default_direction_unsorted', 'asc');
            $direction = is_string($direction) ? strtolower($direction) : 'asc';

            if (! in_array($direction, ['asc', 'desc'], true)) {
                $direction = 'asc';
            }
        }

        $icon = static::getIconHtml($icon);

        return [$icon, $direction];
    }

    private static function selectIcon(string $sortColumn): string
    {
        $icon = config('sortable.icons.default');

        foreach ((array) config('sortable.types', []) as $value) {
            if (in_array($sortColumn, (array) ($value['fields'] ?? []), true)) {
                $icon = $value['icon'];
            }
        }

        return $icon;
    }

    /**
     * @param string|null $icon
     */
    private static function getTrailingTag($icon): string
    {
        if (! config('sortable.icons.enabled')) {
            return '</a>';
        }

        if (config('sortable.icons.clickable') === true) {
            return $icon . '</a>';
        }

        return '</a>' . $icon;
    }

    /**
     * Take care of special case, when `class` is passed to the sortablelink.
     *
     * @param  array<string, mixed>  $anchorAttributes
     */
    private static function getAnchorClass(string $sortColumn, array &$anchorAttributes = []): string
    {
        $class = [];

        $anchorClass = config('sortable.anchor_class');
        if ($anchorClass !== null) {
            $class[] = $anchorClass;
        }

        $activeClass = config('sortable.active_anchor_class');
        if (($activeClass !== null) && self::shouldShowActive($sortColumn)) {
            $class[] = $activeClass;
        }

        $directionClassPrefix = config('sortable.direction_anchor_class_prefix');
        if (($directionClassPrefix !== null) && self::shouldShowActive($sortColumn)
            && in_array(self::getRequestDirection(), ['asc', 'desc'], true)) {
            $class[] = $directionClassPrefix . ((self::getRequestDirection() === 'asc')
                                                    ? config('sortable.icons.asc_suffix', '-asc')
                                                    : config('sortable.icons.desc_suffix', '-desc'));
        }

        if (isset($anchorAttributes['class'])) {
            $class = array_merge($class, explode(' ', (string) $anchorAttributes['class']));

            unset($anchorAttributes['class']);
        }

        $class = array_filter($class, function ($value) {
            return (string) $value !== '';
        });

        return (empty($class)) ? '' : ' class="' . e(implode(' ', $class)) . '"';
    }

    /**
     * The sorting itself accepts the direction in any case (DESC), so the link has to do the same.
     */
    private static function getRequestDirection(): ?string
    {
        $direction = request()->input('direction');

        return is_string($direction) ? strtolower($direction) : null;
    }

    private static function shouldShowActive(string $sortColumn): bool
    {
        return request()->has('sort') && (request()->input('sort') === $sortColumn);
    }

    /**
     * @param  array<string, mixed>  $queryParameters
     */
    private static function buildQueryString(array $queryParameters, string $sortParameter, string $direction): string
    {
        $checkStrlenOrArray = function ($element) {
            return is_array($element) || (is_scalar($element) && (string) $element !== '');
        };

        // Only the query string is persisted, the request body (passwords, _token...) must never end up in a link
        $persistParameters = array_filter(
            Arr::except(request()->query(), ['sort', 'direction', 'page', '_token', '_method']),
            $checkStrlenOrArray
        );

        $queryString       = http_build_query(array_merge($queryParameters, $persistParameters, [
            'sort'      => $sortParameter,
            'direction' => $direction,
        ]));

        return $queryString;
    }

    /**
     * @param  array<int|string, mixed>  $anchorAttributes
     */
    private static function buildAnchorAttributesString(array $anchorAttributes): string
    {
        if (empty($anchorAttributes)) {
            return '';
        }

        unset($anchorAttributes['href']);

        $attributes = [];
        foreach ($anchorAttributes as $k => $v) {
            // Drop anything that is not a valid attribute name, it could break out of the tag
            if (! is_string($k) || ! preg_match('/^[A-Za-z_:][-A-Za-z0-9_:.]*$/', $k)) {
                continue;
            }

            if (is_array($v) || (is_object($v) && ! method_exists($v, '__toString')) || $v === false) {
                continue;
            }

            // Boolean attributes (download, hidden...) are rendered without a value
            if ($v === true) {
                $attributes[] = $k;

                continue;
            }

            $attributes[] = $k . ('' != $v ? '="' . e((string) $v) . '"' : '');
        }

        return empty($attributes) ? '' : ' ' . implode(' ', $attributes);
    }

    /**
     * @param  array<string, mixed>  $anchorAttributes
     */
    private static function buildUrl(string $queryString, array $anchorAttributes): string
    {
        // Keep the leading slash, so the request path is never taken as a full URL (javascript://...)
        $path = '/' . ltrim(request()->path(), '/');

        if (isset($anchorAttributes['href']) && is_string($anchorAttributes['href']) && self::isSafeHref($anchorAttributes['href'])) {
            $path = $anchorAttributes['href'];
        }

        // Keep the fragment at the end and append to an existing query string of a custom href
        $fragment = '';

        if (($position = strpos($path, '#')) !== false) {
            $fragment = substr($path, $position);
            $path     = substr($path, 0, $position);
        }

        $separator = str_contains($path, '?') ? '&' : '?';

        $url = url($path . $separator . $queryString) . $fragment;

        return self::isSafeHref($url) ? $url : url('/?' . $queryString);
    }

    /**
     * Reject script-capable URL schemes such as javascript: or data:
     */
    private static function isSafeHref(string $href): bool
    {
        // Browsers ignore control characters and whitespace inside the scheme
        $normalized = strtolower(preg_replace('/[\x00-\x20\x7F]+/', '', $href));

        foreach (['javascript:', 'vbscript:', 'data:'] as $scheme) {
            if (str_starts_with($normalized, $scheme)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string|null $icon
     */
    public static function getIconHtml($icon): string
    {
        if ($icon === null) {
            return '';
        }

        $prefix = config('sortable.icons.prefix');
        $suffix = config('sortable.icons.suffix');
        $wrapper = config('sortable.icons.wrapper');

        $prefix  = is_scalar($prefix) ? (string) $prefix : '';
        $suffix  = is_scalar($suffix) ? (string) $suffix : '';
        $wrapper = is_string($wrapper) ? $wrapper : '{icon}';

        return $prefix . str_replace('{icon}', (string) $icon, $wrapper) . $suffix;
    }
}
