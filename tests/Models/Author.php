<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

class Author extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public $sortable = [
        'name',
        'publisher',
    ];

    public function publisher()
    {
        return $this->belongsTo(Publisher::class);
    }

    public function novels()
    {
        return $this->hasMany(Novel::class);
    }
}
