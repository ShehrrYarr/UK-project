<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\RefundService;

/** Receipt contents for a stored order. The till builds the same structure itself when offline. */
final class Receipt
{
    /** @return array<string, ?string> the part that is the same on every receipt */
    public static function heading(Tenant $tenant, Shop $shop): array
    {
        return [
            'business' => $tenant->name, 'shop' => $shop->name, 'address' => $shop->address ?? $tenant->address, 'postcode' => $shop->postcode,
            'phone' => $shop->phone, 'vat_number' => $tenant->vat_number, 'footer' => $shop->receipt_footer,
        ];
    }

    /** @return array<string, mixed> money in pence */
    public static function for(Order $order): array
    {
        $order->loadMissing(['items', 'fees', 'payments', 'refunds.creator', 'creator', 'shop', 'tenant', 'online']);
        $pence = fn (?string $amount) => Decimal::toPence($amount ?? '0');
        $children = $order->items->whereNotNull('parent_id')->groupBy('parent_id');
        $refunded = RefundService::refundedQuantities($order);

        $rates = [];
        foreach ([...$order->items->where('type', '!=', 'combo'), ...$order->fees] as $row) {
            $rate = $pence($row->tax_rate);
            $rates[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0, 'gross' => 0];
            $rates[$rate]['net'] += $pence($row->net_amount);
            $rates[$rate]['vat'] += $pence($row->vat_amount);
            $rates[$rate]['gross'] += $pence($row instanceof OrderItem ? $row->line_total : $row->total_amount);
        }
        krsort($rates);

        return self::heading($order->tenant, $order->shop) + [
            'id' => $order->id,
            'uuid' => $order->client_uuid,
            'order_no' => $order->order_no,
            'order_type' => $order->typeLabel(),
            'online' => self::customer($order),
            'status' => $order->status->value,
            'payment_status' => $order->payment_status->value,
            'time' => local_time($order->placed_at),
            'cashier' => $order->creator?->name,
            'prices_include_vat' => $order->prices_include_vat,
            'notes' => $order->kitchen_notes,
            'lines' => $order->items->whereNull('parent_id')->map(fn (OrderItem $item) => self::line($item) + [
                'components' => ($children[$item->id] ?? collect())->map(self::line(...))->values()->all(),
                'refunded' => $refunded[$item->id] ?? 0,
            ])->values()->all(),
            'subtotal' => $pence($order->subtotal),
            'discount_name' => $order->discount_name,
            'discount' => $pence($order->discount_amount),
            'fees' => $order->fees->map(fn ($fee) => ['name' => $fee->name, 'amount' => $pence($order->prices_include_vat ? $fee->total_amount : $fee->net_amount)])->all(),
            'net' => $pence($order->net_amount),
            'vat' => $pence($order->vat_amount),
            'total' => $pence($order->total_amount),
            'vat_lines' => array_values($rates),
            'payments' => $order->payments->map(fn ($payment) => ['method' => $payment->method->value, 'amount' => $pence($payment->amount),
                'tendered' => $payment->tendered === null ? null : $pence($payment->tendered), 'change' => $pence($payment->change_given)])->all(),
            'refunds' => $order->refunds->map(fn ($refund) => ['method' => $refund->method->value, 'amount' => $pence($refund->amount),
                'time' => local_time($refund->created_at), 'reason' => $refund->reason, 'by' => $refund->creator?->name])->all(),
            'cancel_reason' => $order->cancel_reason,
        ];
    }

    /** @return array<string, mixed>|null who an online order is for */
    private static function customer(Order $order): ?array
    {
        $online = $order->online;

        return $online ? [
            'name' => $online->customer_name, 'phone' => $online->customer_phone, 'address' => $online->isDelivery() ? $online->address() : null,
            'delivery_notes' => $online->delivery_notes, 'due' => local_time($online->due_at, 'H:i'), 'by_card' => $online->payment_method === 'card',
        ] : null;
    }

    /** @return array<string, mixed> */
    private static function line(OrderItem $item): array
    {
        return [
            'id' => $item->id, 'name' => $item->item_name, 'quantity' => $item->quantity, 'amount' => Decimal::toPence($item->unit_price) * $item->quantity,
            'modifiers' => array_column($item->modifiers_json ?? [], 'name'), 'allergens' => $item->allergens_json ?? [], 'notes' => $item->notes,
        ];
    }
}
