<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

class Writer extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public $sortable = [
        'name',
        'books',
    ];

    public $sortableAs = [
        'books_count',
    ];

    public function books()
    {
        return $this->hasMany(Book::class);
    }

    public function booksSortable($query, $direction)
    {
        return $query->withCount('books')->orderBy('books_count', $direction);
    }
}
