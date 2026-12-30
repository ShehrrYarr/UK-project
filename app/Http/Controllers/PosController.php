<?php

namespace App\Http\Controllers;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\PosException;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\Till;
use App\Models\User;
use App\Services\MenuCatalog;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\ShiftService;
use App\Services\StaffPin;
use App\Support\Decimal;
use App\Support\Receipt;
use App\Support\ShopPulse;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** The till's JSON API. Tenant, shop and role checks happen in the route middleware. */
class PosController extends Controller
{
    private const ORDERS_SHOWN = 50;

    private const APPROVAL = ['cashier_id' => 'nullable|required_with:manager_id|integer', 'manager_id' => 'nullable|integer', 'pin' => 'required|digits_between:4,6', 'device_id' => 'required_without:manager_id|uuid'];

    protected Shop $shop;

    public function __construct(protected TenantContext $context, protected ShiftService $shifts) {}

    /**
     * Laravel calls this once the middleware has set the shop. Arguments are matched by
     * name, so actions can leave out the tenant and shop parts of the URL.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function callAction(string $method, array $parameters): mixed
    {
        $this->shop = $this->context->shop();

        return app()->call([$this, $method], request()->route()->parameters());
    }

    public function page(): View
    {
        return view('pos.index', ['shop' => $this->shop]);
    }

    /** Everything a till stores so that it can keep selling without a connection. */
    public function bundle(MenuCatalog $menus): JsonResponse
    {
        $user = Auth::guard('web')->user();

        return response()->json($this->sellingData($menus) + [
            'csrf' => csrf_token(),
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role->value],
        ])->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> the menu, staff and tills, the same for the browser and the app */
    protected function sellingData(MenuCatalog $menus): array
    {
        $staff = StaffPin::peopleAt($this->shop)->orderBy('name')->get();
        $catalog = $menus->current($this->shop);
        $today = now(tenant_timezone())->toDateString();
        $open = Shift::where('status', 'open')->get()->keyBy('till_id');

        return [
            'menu_hash' => $catalog['hash'],
            'menu' => $catalog['data'],
            'receipt' => Receipt::heading($this->context->tenant(), $this->shop),
            'timezone' => tenant_timezone(),
            'staff' => $staff->map(fn (User $person) => [
                'id' => $person->id, 'name' => $person->name, 'role' => $person->role->value,
                'manager' => in_array($person->role, StaffPin::MANAGER_ROLES, true),
                'pin' => $person->pin_offline, 'iterations' => User::PIN_ITERATIONS,
            ])->all(),
            'tills' => Till::where('is_active', true)->orderBy('code')->get()->map(fn (Till $till) => [
                'id' => $till->id, 'name' => $till->name, 'code' => $till->code, 'device_id' => $till->device_id,
                'shift' => $open->has($till->id) ? ['id' => $open[$till->id]->id, 'opened' => local_time($open[$till->id]->opened_at, 'd/m H:i')] : null,
                'last_number' => $this->lastNumber($till, $today),
            ])->all(),
            'today' => $today,
        ];
    }

    public function linkTill(Request $request): JsonResponse
    {
        $data = $request->validate(['till_id' => 'required|integer', 'device_id' => 'required|uuid']);

        // In the demo the next visitor simply takes over.
        Till::link($data['till_id'], $data['device_id'], takeOver: $this->context->tenant()->is_demo);

        return response()->json(['ok' => true]);
    }

    public function pin(Request $request, StaffPin $pins): JsonResponse
    {
        // POS 1.0 sends who it is as well.
        $data = $request->validate(['user_id' => 'nullable|integer', 'pin' => 'required|digits_between:4,6', 'device_id' => 'required_without:user_id|uuid']);
        $user = isset($data['user_id']) ? $pins->check($this->shop, $data['user_id'], $data['pin']) : $pins->identify($this->shop, $data['pin'], $this->pinPlace($request));

        return response()->json(['id' => $user->id, 'name' => $user->name, 'role' => $user->role->value]);
    }

    public function openShift(Request $request): JsonResponse
    {
        $data = $request->validate(['till_id' => 'required|integer', 'device_id' => 'required|uuid', 'cashier_id' => 'required|integer', 'opening_cash' => 'required|integer|min:0|max:10000000']);
        $till = $this->till($data['till_id'], $data['device_id']);
        $shift = $this->shifts->open($till, $this->cashier($data['cashier_id']), Decimal::fromPence($data['opening_cash']));

        return response()->json(['id' => $shift->id, 'opened' => local_time($shift->opened_at, 'd/m H:i')], 201);
    }

    public function shift(int $shift): JsonResponse
    {
        return response()->json($this->shifts->report(Shift::findOrFail($shift)));
    }

    public function moveCash(Request $request, int $shift): JsonResponse
    {
        $data = $request->validate(['cashier_id' => 'required|integer', 'type' => 'required|in:in,out', 'amount' => 'required|integer|min:1|max:10000000', 'reason' => 'required|string|max:255']);
        $shift = Shift::findOrFail($shift);
        $this->shifts->moveCash($shift, $this->cashier($data['cashier_id']), $data['type'], Decimal::fromPence($data['amount']), $data['reason']);

        return response()->json($this->shifts->report($shift));
    }

    public function closeShift(Request $request, int $shift): JsonResponse
    {
        $data = $request->validate(['cashier_id' => 'required|integer', 'actual_cash' => 'required|integer|min:0|max:100000000', 'notes' => 'nullable|string|max:1000']);
        $shift = $this->shifts->close(Shift::findOrFail($shift), $this->cashier($data['cashier_id']), Decimal::fromPence($data['actual_cash']), $data['notes'] ?? null);

        return response()->json($this->shifts->report($shift));
    }

    public function orders(Request $request): JsonResponse
    {
        $search = addcslashes((string) $request->query('q', ''), '%_\\');
        $find = fn () => Order::with(['items', 'fees', 'payments', 'refunds.creator', 'creator', 'shop', 'tenant', 'online'])
            ->when($search !== '', fn ($query) => $query->where('order_no', 'like', "%{$search}%"))->latest('placed_at')->limit(self::ORDERS_SHOWN);

        // An unpaid order stays at the top until someone deals with it. Two searches, because one for "today or unpaid" reads every order the shop ever had.
        $unpaid = $find()->where('payment_status', PaymentStatus::Unpaid)->where('status', '!=', OrderStatus::Cancelled)->get();
        $others = $find()->where(fn ($query) => $query->where('payment_status', '!=', PaymentStatus::Unpaid)->orWhere('status', OrderStatus::Cancelled))
            ->when($search === '', fn ($query) => $query->where('business_date', now(tenant_timezone())->toDateString()))->get();

        return response()->json($unpaid->concat($others)->take(self::ORDERS_SHOWN)->map(Receipt::for(...))->values());
    }

    /** Online orders that still need an answer, so the till can call someone over. */
    public function onlineWaiting(): JsonResponse
    {
        $waiting = OnlineOrder::where('state', OnlineOrderState::Placed)->where('accept_by', '>', now());

        return response()->json(['count' => $waiting->count(), 'latest' => (int) $waiting->max('id'), 'pulse' => ShopPulse::path($this->shop->id)]);
    }

    public function placeOrder(Request $request, OrderService $orders): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|uuid',
            'device_id' => 'required|uuid',
            'shift_id' => 'required|integer',
            'cashier_id' => 'required|integer',
            'order_no' => ['required', 'regex:/^[A-Z0-9]{1,5}-\d{4,6}$/'],
            'order_type' => 'required|in:eat_in,takeaway',
            'menu_hash' => 'required|string|size:64',
            'offline' => 'required|boolean',
            'placed_at' => 'required|date',
            'total' => 'required|integer|min:0',
            'notes' => 'nullable|string|max:500',
            'discount_id' => 'nullable|integer',
            'fee_ids' => 'present|array|max:50',
            'fee_ids.*' => 'integer',
            'items' => 'required|array|min:1|max:200',
            'items.*.item_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:999',
            'items.*.notes' => 'nullable|string|max:255',
            'items.*.modifiers' => 'array|max:50',
            'items.*.modifiers.*' => 'integer',
            'items.*.choices' => 'array|max:20',
            'items.*.choices.*.slot_id' => 'required|integer',
            'items.*.choices.*.item_id' => 'required|integer',
            'items.*.choices.*.modifiers' => 'array|max:50',
            'items.*.choices.*.modifiers.*' => 'integer',
        ] + $this->paymentRules());
        $data['offline'] = (bool) $data['offline'];

        // A sale made offline is kept even if that cashier has been deactivated since.
        $order = $orders->place($this->shop, $data, $this->cashier($data['cashier_id'], evenInactive: $data['offline']));

        return response()->json(Receipt::for($order), $order->wasRecentlyCreated ? 201 : 200);
    }

    public function payOrder(Request $request, int $order, OrderService $orders): JsonResponse
    {
        $data = $request->validate(['shift_id' => 'required|integer', 'cashier_id' => 'required|integer'] + $this->paymentRules());

        return response()->json(Receipt::for($orders->pay(Order::findOrFail($order), Shift::findOrFail($data['shift_id']), $data['payments'], $this->cashier($data['cashier_id']))->refresh()));
    }

    public function refundOrder(Request $request, int $order, RefundService $refunds, StaffPin $pins): JsonResponse
    {
        $data = $request->validate([
            'shift_id' => 'required|integer', ...self::APPROVAL,
            'items' => 'required|array|min:1', 'items.*.id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:0|max:999',
            'method' => 'required|in:cash,card', 'reason' => 'required|string|max:255', 'prepared' => 'required|boolean',
        ]);
        [$person, $approver] = $this->approval($request, $data, $pins);
        $order = Order::findOrFail($order);
        $refunds->refund($order, Shift::findOrFail($data['shift_id']), array_column($data['items'], 'quantity', 'id'),
            $data['method'], $data['reason'], (bool) $data['prepared'], $person, $approver);

        return response()->json(Receipt::for($order->refresh()));
    }

    public function cancelOrder(Request $request, int $order, RefundService $refunds, StaffPin $pins): JsonResponse
    {
        $data = $request->validate([...self::APPROVAL, 'reason' => 'required|string|max:200', 'prepared' => 'required|boolean']);
        [$person, $approver] = $this->approval($request, $data, $pins);
        $by = ($person->is($approver) ? 'cancelled' : 'approved')." by {$approver->name}";
        $order = $refunds->cancel(Order::findOrFail($order), mb_substr("{$data['reason']} ({$by})", 0, 240), (bool) $data['prepared'], $person);

        return response()->json(Receipt::for($order->refresh()));
    }

    /**
     * Who refunds or cancels. Anyone at the till may, with their own PIN. POS 1.0 still names a cashier and the manager who approves.
     *
     * @param  array<string, mixed>  $data  validated with APPROVAL
     * @return array{User, User} the person at the till, and whose PIN it was
     */
    private function approval(Request $request, array $data, StaffPin $pins): array
    {
        if (isset($data['manager_id'])) {
            $manager = $pins->check($this->shop, $data['manager_id'], $data['pin'], StaffPin::MANAGER_ROLES);

            return [$this->cashier($data['cashier_id']), $manager];
        }
        $person = $pins->identify($this->shop, $data['pin'], $this->pinPlace($request));

        return [$person, $person];
    }

    /** What wrong PINs are counted for: this device. A browser could make up a device, so one without a till counts for its login. */
    private function pinPlace(Request $request): string
    {
        $device = (string) $request->input('device_id');
        $known = $request->attributes->has('device') || Till::where('device_id', $device)->exists();

        return $known ? "device:{$device}" : 'login:'.Auth::guard('web')->id();
    }

    /** @return array<string, string> */
    private function paymentRules(): array
    {
        return [
            'payments' => 'present|array|max:2',
            'payments.*.method' => 'required|in:cash,card|distinct',
            'payments.*.amount' => 'required|integer|min:0|max:100000000',
            'payments.*.tendered' => 'nullable|integer|min:0|max:100000000',
        ];
    }

    private function till(int $id, string $deviceId): Till
    {
        $till = Till::where('is_active', true)->findOrFail($id);
        if ($till->device_id !== $deviceId) {
            throw new PosException('This till is now used on another device.', 'till_taken', 409);
        }

        return $till;
    }

    protected function cashier(int $id, bool $evenInactive = false): User
    {
        $user = User::whereIn('role', StaffPin::POS_ROLES)->when($evenInactive, fn ($query) => $query->withTrashed())->find($id);
        if (! $user || (! $evenInactive && (! $user->is_active || ! $user->canAccessShop($this->shop)))) {
            throw new PosException('This person cannot use the till.', 'cashier_invalid', 403);
        }

        return $user;
    }

    private function lastNumber(Till $till, string $date): int
    {
        $prefix = $till->code.'-';

        return (int) Order::where('business_date', $date)->where('order_no', 'like', $prefix.'%')->pluck('order_no')
            ->map(fn (string $number) => (int) explode('-', substr($number, strlen($prefix)))[0])->max();
    }
}
