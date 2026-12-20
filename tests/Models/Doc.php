<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * No $sortable defined, two relations to the same table and a MorphTo relation.
 */
class Doc extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'customer_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'vendor_id');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
