<?php

namespace Akaunting\Sortable\Support;

use Akaunting\Sortable\Exceptions\SortableException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class SortableLink
{
    /**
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
     * Explodes parameter if possible and returns array [column, relation]
     * Empty array is returned if explode could not run eg: separator was not found.
     *
     * @throws SortableException
     */
    public static function explodeSortParameter(string $parameter): array
    {
        $separator = config('sortable.relation_column_separator');

        if (Str::contains($parameter, $separator)) {
            $oneToOneSort = explode($separator, $parameter);

            if (count($oneToOneSort) !== 2) {
                throw new SortableException();
            }

            return $oneToOneSort;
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

        if ($title === null) {
            $title = $sortColumn;
        } elseif (! config('sortable.format_custom_titles')) {
            return $title;
        }

        $formatting_function = config('sortable.formatting_function');
        if (! is_null($formatting_function) && function_exists($formatting_function)) {
            $title = call_user_func($formatting_function, $title);
        }

        // clear special chars
        $title = htmlspecialchars_decode($title, ENT_QUOTES);

        return $title;
    }

    private static function getDirectionAndIcon($sortColumn, $sortParameter): array
    {
        $icon = self::selectIcon($sortColumn);

        $sort = request()->input('sort');
        $dir = request()->input('direction');

        if (($sort == $sortParameter) && in_array($dir, ['asc', 'desc'])) {
            $icon .= ($dir === 'asc')
                            ? config('sortable.icons.asc_suffix')
                            : config('sortable.icons.desc_suffix');

            $direction = ($dir === 'desc') ? 'asc' : 'desc';
        } else {
            $icon      = config('sortable.icons.sortable');
            $direction = config('sortable.default_direction_unsorted');
        }

        $icon = static::getIconHtml($icon);

        return [$icon, $direction];
    }

    private static function selectIcon($sortColumn): string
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
        if (($directionClassPrefix !== null) && self::shouldShowActive($sortColumn)) {
            $class[] = $directionClassPrefix . ((request()->input('direction') === 'asc')
                                                    ? config('sortable.icons.asc_suffix', '-asc')
                                                    : config('sortable.icons.desc_suffix', '-desc'));
        }

        if (isset($anchorAttributes['class'])) {
            $class = array_merge($class, explode(' ', (string) $anchorAttributes['class']));

            unset($anchorAttributes['class']);
        }

        $class = array_filter($class, function ($value) {
            return $value !== null && $value !== '';
        });

        return (empty($class)) ? '' : ' class="' . e(implode(' ', $class)) . '"';
    }

    private static function shouldShowActive(string $sortColumn): bool
    {
        return request()->has('sort') && (request()->input('sort') === $sortColumn);
    }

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

            if (is_array($v) || is_object($v)) {
                continue;
            }

            $attributes[] = $k . ('' != $v ? '="' . e((string) $v) . '"' : '');
        }

        return empty($attributes) ? '' : ' ' . implode(' ', $attributes);
    }

    private static function buildUrl(string $queryString, array $anchorAttributes): string
    {
        // Keep the leading slash, so the request path is never taken as a full URL (javascript://...)
        $path = '/' . ltrim(request()->path(), '/');

        if (isset($anchorAttributes['href']) && is_string($anchorAttributes['href']) && self::isSafeHref($anchorAttributes['href'])) {
            $path = $anchorAttributes['href'];
        }

        $url = url($path . "?" . $queryString);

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

        return $prefix . str_replace('{icon}', $icon, $wrapper) . $suffix;
    }
}
