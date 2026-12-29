<?php

namespace App\Payments\Kiosk;

use App\Models\KioskOrder;
use App\Payments\PaymentFailed;

/**
 * A card reader next to a kiosk. The server asks the card company to start a payment on it, the customer taps their
 * card, and the server asks what became of it. Unlike an online order the money is taken at once.
 *
 * To connect a company, write a class like SimulatedReader and return it from CardReaders.
 */
interface CardReader
{
    public function name(): string;

    /**
     * Wakes the reader up with the amount on it. Give the card company the order's client_uuid as well, so that a
     * payment can be found again when the server stops before it has stored the reference.
     *
     * @return string the card company's reference
     *
     * @throws PaymentFailed
     */
    public function start(KioskOrder $order): string;

    /**
     * @return array{state: string} pending | approved | declined | cancelled
     *
     * @throws PaymentFailed
     */
    public function find(string $ref): array;

    /**
     * Stops a payment that is still pending. The customer can have paid in the same moment, so ask find() afterwards.
     *
     * @throws PaymentFailed
     */
    public function cancel(string $ref): void;

    /**
     * @param  string  $key  the same key never refunds twice
     *
     * @throws PaymentFailed
     */
    public function refund(string $ref, int $pence, string $key): void;
}
