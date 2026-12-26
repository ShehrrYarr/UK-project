<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A refusal the till shows to the cashier. The reason code lets the till react to it. */
class PosException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'rejected', public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], $this->status);
    }

    public function report(): bool
    {
        return true; // expected, so it is not logged as an error
    }
}
