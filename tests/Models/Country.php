<?php

namespace Akaunting\Sortable\Tests\Models;

use Illuminate\Database\Eloquent\Model;

class Country extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public $sortable = ['name'];
}
