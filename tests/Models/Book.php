<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

/**
 * Allows the "writer" relation as a whole, the columns are checked against Writer's $sortable.
 */
class Book extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public $sortable = [
        'title',
        'writer',
    ];

    public function writer()
    {
        return $this->belongsTo(Writer::class);
    }
}
