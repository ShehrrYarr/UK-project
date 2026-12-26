<?php

namespace App\Payments;

use App\Models\OnlineOrder;

/**
 * Takes card money in two steps: it is reserved when the customer pays, then captured
 * when the shop accepts, or released when it does not.
 */
interface PaymentGateway
{
    public function name(): string;

    /** Safe to show in the browser. */
    public function publicKey(): string;

    /**
     * @return array{ref: string, secret: string} the secret lets this customer's browser finish the payment
     *
     * @throws PaymentFailed
     */
    public function start(OnlineOrder $order): array;

    /**
     * @return array{state: string, amount: int, secret: string} state: pending | authorised | captured | released
     *
     * @throws PaymentFailed
     */
    public function find(string $ref): array;

    /** @throws PaymentFailed */
    public function capture(string $ref): void;

    /** @throws PaymentFailed */
    public function release(string $ref): void;

    /**
     * @param  string  $key  the same key never refunds twice
     *
     * @throws PaymentFailed
     */
    public function refund(string $ref, int $pence, string $key): void;
}
