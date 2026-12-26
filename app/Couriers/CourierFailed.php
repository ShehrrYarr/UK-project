<?php

namespace App\Couriers;

use RuntimeException;

/** The message is safe to show to staff. */
class CourierFailed extends RuntimeException
{
    /** @param  bool  $unsure  the request may have worked although no answer arrived */
    public function __construct(string $message, public readonly bool $unsure = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
