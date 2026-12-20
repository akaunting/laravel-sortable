<?php

namespace Akaunting\Sortable\Exceptions;

use Exception;
use Throwable;

class SortableException extends Exception
{
    /**
     * @param  string  $message  the relation name for the codes 1 and 2
     * @param  int  $code  0: invalid sort argument, 1: missing relation, 2: unsupported relation
     */
    public function __construct($message = '', $code = 0, ?Throwable $previous = null)
    {
        switch ($code) {
            case 0:
                $message = 'Invalid sort argument.';
                break;
            case 1:
                $message = 'Relation \'' . $message . '\' does not exist.';
                break;
            case 2:
                $message = 'Relation \'' . $message . '\' is not instance of HasOne, MorphOne or BelongsTo.';
                break;
        }

        parent::__construct($message, $code, $previous);
    }
}
