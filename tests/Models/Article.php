<?php

namespace Akaunting\Sortable\Tests\Models;

use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * No $sortable defined, columns and relations are checked with the schema fallback.
 */
class Article extends Model
{
    use Sortable;

    public $timestamps = false;

    protected $guarded = [];

    public function writer(): BelongsTo
    {
        return $this->belongsTo(Writer::class);
    }

    /**
     * A relation without return type, only usable from the request when listed in $sortable.
     */
    public function untypedWriter()
    {
        return $this->belongsTo(Writer::class, 'writer_id');
    }

    /**
     * A method with a side effect, it must never be called from the request.
     */
    public function markRead()
    {
        static::$calls[] = 'markRead';

        return $this->belongsTo(Writer::class);
    }

    /**
     * A helper failing on a blank model.
     */
    public function writerName()
    {
        return $this->writer->name;
    }

    /**
     * @var array<int, string>
     */
    public static $calls = [];

    public function books()
    {
        return $this->hasMany(Book::class, 'writer_id', 'writer_id');
    }
}
