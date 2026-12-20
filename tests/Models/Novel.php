<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

class Novel extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public $sortable = [
        'title',
        'price',
        'author',
    ];

    public function author()
    {
        return $this->belongsTo(Author::class);
    }
}
