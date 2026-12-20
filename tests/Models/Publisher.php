<?php

namespace Akaunting\Sortable\Tests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * No $sortable defined, columns and relations are checked with the schema fallback.
 */
class Publisher extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['secret'];

    public function country()
    {
        return $this->belongsTo(Country::class);
    }
}
