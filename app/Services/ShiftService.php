<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\PosException;
use App\Models\CashMovement;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Shift;
use App\Models\Till;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ShiftService
{
    public function __construct(private ReportService $reports) {}

    public function open(Till $till, User $user, string $openingCash): Shift
    {
        return DB::transaction(function () use ($till, $user, $openingCash) {
            Till::lockForUpdate()->findOrFail($till->id);
            if (Shift::where('till_id', $till->id)->where('status', 'open')->exists()) {
                throw new PosException('This till already has an open shift.', 'shift_open', 409);
            }

            return Shift::create(['shop_id' => $till->shop_id, 'till_id' => $till->id, 'opened_by' => $user->id, 'opened_at' => now(), 'opening_cash' => $openingCash])->refresh();
        });
    }

    public function moveCash(Shift $shift, User $user, string $type, string $amount, string $reason): CashMovement
    {
        return DB::transaction(function () use ($shift, $user, $type, $amount, $reason) {
            $shift = $this->lockOpen($shift);

            return CashMovement::create(['shop_id' => $shift->shop_id, 'shift_id' => $shift->id, 'type' => $type, 'amount' => $amount, 'reason' => $reason, 'created_by' => $user->id]);
        });
    }

    public function close(Shift $shift, User $user, string $actualCash, ?string $notes): Shift
    {
        return DB::transaction(function () use ($shift, $user, $actualCash, $notes) {
            $shift = $this->lockOpen($shift);
            $shift->update([
                'status' => 'closed', 'closed_by' => $user->id, 'closed_at' => now(), 'actual_cash' => $actualCash,
                'expected_cash' => $this->expectedCash($shift), 'notes' => $notes,
            ]);

            return $shift;
        });
    }

    /** An offline sale can arrive after its shift was closed; the expected cash must include it. */
    public function includeLateSale(Shift $shift): void
    {
        if ($shift->status === 'closed') {
            $shift->update(['expected_cash' => $this->expectedCash($shift)]);
        }
    }

    public function lockOpen(Shift $shift): Shift
    {
        $shift = Shift::lockForUpdate()->findOrFail($shift->id);
        if ($shift->status !== 'open') {
            throw new PosException('This shift is closed. Open a new one to continue.', 'shift_closed', 409);
        }

        return $shift;
    }

    /** Float + cash sales - cash refunds + cash paid in - cash paid out. */
    public function expectedCash(Shift $shift): string
    {
        $sum = fn ($query) => bcadd((string) $query->sum('amount'), '0', 2);
        $total = bcadd($shift->opening_cash, $sum(Payment::where('shift_id', $shift->id)->where('method', 'cash')), 2);
        $total = bcsub($total, $sum(Refund::where('shift_id', $shift->id)->where('method', 'cash')), 2);
        $total = bcadd($total, $sum(CashMovement::where('shift_id', $shift->id)->where('type', 'in')), 2);

        return bcsub($total, $sum(CashMovement::where('shift_id', $shift->id)->where('type', 'out')), 2);
    }

    /** The figures on an X report (shift still open) or Z report (closed). */
    public function report(Shift $shift): array
    {
        $shift->loadMissing(['till', 'opener', 'closer', 'shop']);
        $orders = fn () => Order::countsAsSale()->where('shift_id', $shift->id);
        $sales = $orders()->selectRaw('count(*) as orders, coalesce(sum(total_amount),0) as gross, coalesce(sum(net_amount),0) as net, coalesce(sum(vat_amount),0) as vat, coalesce(sum(discount_amount),0) as discounts, coalesce(sum(fee_amount),0) as fees')->toBase()->first();
        $payments = Payment::where('shift_id', $shift->id)->groupBy('method')->selectRaw('method, sum(amount) as total')->toBase()->pluck('total', 'method');
        $refunds = Refund::where('shift_id', $shift->id)->groupBy('method')->selectRaw('method, sum(amount) as total')->toBase()->pluck('total', 'method');
        $cash = CashMovement::where('shift_id', $shift->id)->groupBy('type')->selectRaw('type, sum(amount) as total')->toBase()->pluck('total', 'type');
        $unpaid = Order::where('shift_id', $shift->id)->where('payment_status', PaymentStatus::Unpaid)->where('status', '!=', OrderStatus::Cancelled);
        $expected = $shift->status === 'closed' ? $shift->expected_cash : $this->expectedCash($shift);
        $two = fn ($value) => bcadd((string) ($value ?? '0'), '0', 2);

        return [
            'id' => $shift->id,
            'type' => $shift->status === 'closed' ? 'Z' : 'X',
            'shop' => $shift->shop->name,
            'till' => $shift->till->name.' ('.$shift->till->code.')',
            'opened' => local_time($shift->opened_at).' by '.$shift->opener->name,
            'closed' => $shift->closed_at ? local_time($shift->closed_at).' by '.$shift->closer->name : null,
            'orders' => (int) $sales->orders,
            'gross' => $two($sales->gross), 'net' => $two($sales->net), 'vat' => $two($sales->vat),
            'discounts' => $two($sales->discounts), 'fees' => $two($sales->fees),
            'vat_lines' => $this->reports->vatFor($orders()->select('orders.id'))->map(fn ($row) => (array) $row)->all(),
            'cash_sales' => $two($payments['cash'] ?? 0), 'card_sales' => $two($payments['card'] ?? 0),
            'cash_refunds' => $two($refunds['cash'] ?? 0), 'card_refunds' => $two($refunds['card'] ?? 0), 'online_refunds' => $two($refunds['online'] ?? 0), 'kiosk_refunds' => $two($refunds['kiosk'] ?? 0),
            'refunds' => Refund::with(['order', 'creator'])->where('shift_id', $shift->id)->orderBy('id')->get()->map(fn (Refund $refund) => [
                'order_no' => $refund->order->order_no, 'time' => local_time($refund->created_at, 'd/m H:i'), 'method' => $refund->method->value,
                'amount' => $two($refund->amount), 'reason' => $refund->reason, 'by' => $refund->creator?->name,
            ])->all(),
            // Not part of sales or the drawer. Online orders have no till, so these are for the whole shop.
            'tips' => $this->reports->tips([$shift->opened_at, $shift->closed_at ?? now()], $shift->shop_id)->map(fn ($row) => (array) $row)->all(),
            'opening_cash' => $shift->opening_cash, 'paid_in' => $two($cash['in'] ?? 0), 'paid_out' => $two($cash['out'] ?? 0),
            'expected_cash' => $expected, 'actual_cash' => $shift->actual_cash,
            'difference' => $shift->actual_cash === null ? null : bcsub($shift->actual_cash, $expected, 2),
            'unpaid_orders' => $unpaid->count(), 'unpaid_total' => $two($unpaid->sum('total_amount')),
            'cashiers' => $orders()->leftJoin('users', 'users.id', '=', 'orders.created_by')->groupBy('users.name')
                ->selectRaw('users.name, count(*) as orders, sum(orders.total_amount) as total')->toBase()->get()->map(fn ($row) => (array) $row)->all(),
            'notes' => $shift->notes,
            'printed' => now(tenant_timezone())->format('d/m/Y H:i'),
        ];
    }
}
