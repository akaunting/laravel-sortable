<?php

namespace Akaunting\Sortable\Tests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Contact with a custom sort method using the table name it gets.
 */
class Partner extends Model
{
    public $timestamps = false;

    protected $table = 'contacts';

    protected $guarded = [];

    public $sortable = ['name'];

    public function nameSortable($query, $direction, $table)
    {
        return $query->orderBy($table . '.name', $direction);
    }
}
