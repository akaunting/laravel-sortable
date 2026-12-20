<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

/**
 * No $sortable defined, columns and relations are checked with the schema fallback.
 */
class Article extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public function writer()
    {
        return $this->belongsTo(Writer::class);
    }

    public function books()
    {
        return $this->hasMany(Book::class, 'writer_id', 'writer_id');
    }
}
