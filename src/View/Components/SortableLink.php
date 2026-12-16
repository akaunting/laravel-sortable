<?php

namespace Akaunting\Sortable\View\Components;

use Akaunting\Sortable\Support\SortableLink as Base;
use Illuminate\Support\HtmlString;
use Illuminate\View\Component;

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
     * @var array
     */
    public $query;

    /**
     * The sortablelink arguments.
     *
     * @var array
     */
    public $arguments;

    /**
     * Create the component instance.
     *
     * @param  string  $column
     * @param  string|\Illuminate\Contracts\Support\Htmlable|null  $title
     * @param  array  $query
     * @param  array  $arguments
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
     * The link is returned as an HtmlString on purpose: a plain string returned
     * from a component is compiled by Laravel as a Blade template, which would
     * evaluate request and title data as Blade code.
     *
     * @return \Illuminate\Contracts\Support\Htmlable
     */
    public function render()
    {
        return new HtmlString(Base::render([
            $this->column,
            $this->title,
            $this->query,
            $this->arguments,
        ]));
    }
}
