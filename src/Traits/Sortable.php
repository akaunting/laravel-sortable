<?php

namespace Akaunting\Sortable\Traits;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Support\Sorter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sorting logic lives in the Sorter class, so this trait only adds the
 * scopeSortable() method to the model and can not collide with its own methods.
 */
trait Sortable
{
    /**
     * @param  Builder<static>  $query
     * @param  array<int|string, string>|string|null  $defaultParameters
     * @return Builder<static>
     *
     * @throws SortableException
     */
    public function scopeSortable(Builder $query, $defaultParameters = null): Builder
    {
        return (new Sorter($this))->apply($query, $defaultParameters);
    }
}
