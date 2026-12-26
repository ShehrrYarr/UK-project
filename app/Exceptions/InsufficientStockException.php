<?php

namespace App\Exceptions;

use RuntimeException;

class InsufficientStockException extends RuntimeException
{
    /** @param  list<string>  $ingredients */
    public function __construct(public readonly array $ingredients)
    {
        parent::__construct('Not enough stock: '.implode(', ', $ingredients).'.');
    }
}
