<?php

namespace Akaunting\Sortable\View\Components;

use Akaunting\Sortable\Support\SortableLink as Base;
use Illuminate\Support\HtmlString;
use Illuminate\View\Component;
use Illuminate\View\ComponentAttributeBag;

class SortableLink extends Component
{
    /**
     * The sortablelink column.
     *
     * @var string
     */
    public $column;

    /**
     * The sortablelink title.
     *
     * @var string|\Illuminate\Contracts\Support\Htmlable|null
     */
    public $title;

    /**
     * The sortablelink query.
     *
     * @var array<string, mixed>
     */
    public $query;

    /**
     * The sortablelink arguments.
     *
     * @var array<string, mixed>
     */
    public $arguments;

    /**
     * Create the component instance.
     *
     * @param  string  $column
     * @param  string|\Illuminate\Contracts\Support\Htmlable|null  $title
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $arguments
     * @return void
     */
    public function __construct($column, $title = null, $query = [], $arguments = [])
    {
        $this->column = $column;
        $this->title = $title;
        $this->query = $query;
        $this->arguments = $arguments;
    }

    /**
     * Get the view / contents that represent the component.
     *
     * A fixed view file is returned, never a string: a plain string returned from a component
     * is compiled by Laravel as a Blade template, which would evaluate request and title data
     * as Blade code. The view calls buildLink() with the component's HTML attributes (class,
     * rel...), which are only known when the component is rendered.
     *
     * @return \Illuminate\Contracts\View\View
     */
    public function render()
    {
        return view()->file(__DIR__ . '/views/sortablelink.blade.php');
    }

    /**
     * Build the link, plain HTML attributes of the component are added to the anchor.
     *
     * @param  \Illuminate\View\ComponentAttributeBag|array<string, mixed>  $attributes
     */
    public function buildLink($attributes = []): HtmlString
    {
        if ($attributes instanceof ComponentAttributeBag) {
            $attributes = $attributes->getAttributes();
        }

        // Blade already escaped the attribute values written with {{ }}, the link escapes them again
        $attributes = array_map(function ($value) {
            return is_string($value) ? htmlspecialchars_decode($value, ENT_QUOTES) : $value;
        }, (array) $attributes);
        $arguments = (array) $this->arguments;

        if (isset($attributes['class'], $arguments['class'])) {
            $arguments['class'] = $attributes['class'] . ' ' . $arguments['class'];
        }

        return new HtmlString(Base::render([
            $this->column,
            $this->title,
            $this->query,
            array_merge($attributes, $arguments),
        ]));
    }
}
