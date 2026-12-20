<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Self referencing model with soft deletes, a table qualified global scope
 * (like a company scope) and a protected allowlist.
 */
class Node extends Model
{
    use Sortable, SoftDeletes;

    public $timestamps = false;

    protected $guarded = [];

    protected $sortable = [
        'name',
        'parent.name',
        'parent.secret',
    ];

    protected static function booted()
    {
        static::addGlobalScope('company', function (Builder $builder) {
            $builder->where($builder->getModel()->getTable() . '.company_id', 1);
        });
    }

    public function parent()
    {
        return $this->belongsTo(Node::class, 'parent_id');
    }
}
