<?php

namespace Akaunting\Sortable\Exceptions;

use Exception;
use Throwable;

class SortableException extends Exception
{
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
