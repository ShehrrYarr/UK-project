<?php

namespace App\Couriers;

use App\Models\OnlineOrder;

/**
 * A delivery company the brand has its own account with. To add one, implement this and list it
 * in CourierFactory and on the Connections settings page.
 *
 * Status is always one of Uber's words, which other companies' statuses are translated to:
 * pending | pickup | pickup_complete | dropoff | delivered | canceled | returned
 */
interface Courier
{
    public function key(): string;

    public function name(): string;

    /**
     * @return array{id: string, fee: int, minutes: ?int} fee in pence
     *
     * @throws CourierFailed
     */
    public function quote(OnlineOrder $online): array;

    /**
     * @param  string  $attempt  booking twice with the same value gives the same delivery
     * @return array{ref: string, status: string, url: ?string, fee: ?int, name: ?string, phone: ?string}
     *
     * @throws CourierFailed
     */
    public function book(OnlineOrder $online, string $quoteId, string $attempt): array;

    /**
     * @return array{ref: string, status: string, url: ?string, fee: ?int, name: ?string, phone: ?string}
     *
     * @throws CourierFailed
     */
    public function find(string $ref): array;

    /** @throws CourierFailed */
    public function cancel(string $ref): void;
}
