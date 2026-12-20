<?php

namespace Akaunting\Sortable\Tests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Contact stored on another connection.
 */
class RemoteContact extends Model
{
    public $timestamps = false;

    protected $connection = 'remote';

    protected $table = 'contacts';

    protected $guarded = [];
}
