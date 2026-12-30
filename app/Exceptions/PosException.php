<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A refusal the till shows to the cashier. The reason code lets the till react to it. */
class PosException extends RuntimeException
{
    /** @param  array<string, mixed>  $extra  anything else the app needs to react */
    public function __construct(string $message, public readonly string $reason = 'rejected', public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason] + $this->extra, $this->status);
    }

    public function report(): bool
    {
        return true; // expected, so it is not logged as an error
    }
}
