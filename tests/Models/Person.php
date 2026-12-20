<?php

namespace Akaunting\Sortable\Tests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Contact without $sortable, with a method named like one of its columns.
 */
class Person extends Model
{
    public $timestamps = false;

    protected $table = 'contacts';

    protected $guarded = [];

    public function email()
    {
        return 'not a relation';
    }
}
