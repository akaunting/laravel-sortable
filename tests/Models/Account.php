<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;

/**
 * No $sortable defined, so columns are checked with the Schema fallback.
 */
class Account extends Model
{
    use Sortable;

    protected $hidden = [
        'password',
    ];
}
