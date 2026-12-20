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

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'vendor_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'customer_id');
    }

    /**
     * A typed relation throwing when it is resolved.
     */
    public function broken(): BelongsTo
    {
        throw new \RuntimeException('broken relation');
    }

    /**
     * A relation with a union return type.
     */
    public function either(): BelongsTo|\Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->belongsTo(Contact::class, 'customer_id');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
