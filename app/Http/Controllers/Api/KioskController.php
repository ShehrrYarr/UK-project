<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Device;
use App\Models\KioskOrder;
use App\Models\PromoCode;
use App\Models\Shop;
use App\Models\Storefront;
use App\Models\User;
use App\Payments\Kiosk\CardReaders;
use App\Payments\Kiosk\SimulatedReader;
use App\Payments\PaymentFailed;
use App\Services\KioskMenu;
use App\Services\KioskOrderService;
use App\Services\StaffPin;
use App\Services\StoreCheckout;
use App\Services\TvMenu;
use App\Support\Receipt;
use App\Support\ShopPulse;
use App\Support\StoreContent;
use App\Support\StoreTemplates;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A screen in the shop where customers order for themselves. The device's token has set the brand and the shop. */
class KioskController extends Controller
{
    /** Seconds until a kiosk asks again when nothing seems to have changed. Sold-out dishes come from the stock, which has no change file. */
    private const CHECK = 300;

    private const CHECK_STOCK = 60;

    public function __construct(private TenantContext $context, private KioskOrderService $orders, private CardReaders $readers) {}

    /** Everything the kiosk shows. With ?hash= of the menu it already has, an unchanged menu is left out. */
    public function bundle(Request $request, KioskMenu $menus): JsonResponse
    {
        $tenant = $this->context->tenant();
        $shop = $this->context->shop();
        $storefront = Storefront::current();
        $content = new StoreContent($storefront);
        // Read before the menu, so that a change in between is noticed the next time.
        $pulse = ShopPulse::menuUrl($shop->id);
        $menu = $menus->forApp($shop) + ['fees' => TvMenu::fees($menus->current($shop)['data'])];
        $hash = hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR));

        return response()->json([
            'closed' => $this->orders->closed($this->device($request)),
            'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug, 'logo' => $tenant->logoUrl(), 'is_demo' => $tenant->is_demo],
            'shop' => ['id' => $shop->id, 'name' => $shop->name],
            'colours' => StoreTemplates::colours($storefront->published_template, $storefront->published_content ?? []),
            'banners' => $content->banners(), 'offers' => $content->offers(),
            'pay' => ['card' => $this->readers->current()?->name(), 'minutes' => KioskOrderService::COUNTER_MINUTES],
            'promo_codes' => PromoCode::where('is_active', true)->exists(),
            'managers' => $this->managers($shop),
            'pulse' => $pulse,
            'check' => $shop->block_out_of_stock ? self::CHECK_STOCK : self::CHECK,
            'menu_hash' => $hash,
            'menu' => $request->query('hash') === $hash ? null : $menu,
        ])->header('Cache-Control', 'no-store');
    }

    public function price(Request $request): JsonResponse
    {
        $data = $request->validate($this->basketRules());
        [$priced, $promo] = $this->orders->price($this->context->shop(), $data, $this->customer($request));

        return response()->json([
            'lines' => array_map(fn (array $line) => ['item_id' => $line['item_id'], 'name' => $line['name'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'amount' => $line['amount'],
                'allergens' => $line['components'] === [] ? $line['allergens'] : array_values(array_unique(array_merge(...array_column($line['components'], 'allergens'))))], $priced['lines']),
            'subtotal' => $priced['subtotal'], 'discount' => $priced['discount'], 'discount_name' => $priced['discount_name'],
            'fees' => array_map(fn (array $fee) => ['name' => $fee['name'], 'amount' => $fee['gross']], $priced['fees']),
            'total' => $priced['total'], 'vat' => $priced['vat'],
            'promo' => $promo ? ['code' => $promo->code, 'text' => $promo->describe()] : null,
        ]);
    }

    public function place(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'payment' => 'required|in:card,counter', 'total' => 'required|integer|min:0'] + $this->basketRules());
        $kiosk = $this->orders->create($this->device($request), $data, $this->customer($request));

        return response()->json($this->describe($kiosk), $kiosk->wasRecentlyCreated ? 201 : 200);
    }

    /** The kiosk asks this every few seconds while the customer is at the card reader. */
    public function show(string $order): JsonResponse
    {
        return response()->json($this->describe($this->checked($order)));
    }

    public function cancel(string $order): JsonResponse
    {
        try {
            return response()->json($this->describe($this->orders->cancel($this->find($order))));
        } catch (PaymentFailed $e) {
            report($e);
            throw new PosException('The card reader does not answer. Please ask our staff.', 'payment_failed', 502);
        }
    }

    /** Development and the demo brand only: plays the customer's card. */
    public function testPayment(Request $request, SimulatedReader $reader, string $order): JsonResponse
    {
        $approve = $request->validate(['approve' => 'required|boolean'])['approve'];
        $kiosk = $this->find($order);
        abort_unless($this->context->tenant()->usesTestServices() && $kiosk->gateway === 'simulated' && $kiosk->payment_ref !== null, 404);
        $reader->answer($kiosk->payment_ref, (bool) $approve);

        return response()->json($this->describe($this->checked($order)));
    }

    /** Opens the staff menu on the kiosk. */
    public function staff(Request $request, StaffPin $pins): JsonResponse
    {
        $user = $this->manager($request, $pins);

        return response()->json(['id' => $user->id, 'name' => $user->name, 'paused' => $this->device($request)->paused_at !== null]);
    }

    public function pause(Request $request, StaffPin $pins): JsonResponse
    {
        $paused = (bool) $request->validate(['paused' => 'required|boolean'])['paused'];
        $this->manager($request, $pins);
        $this->device($request)->update(['paused_at' => $paused ? now() : null]);

        return response()->json(['paused' => $paused]);
    }

    /** @return array<string, mixed> */
    private function basketRules(): array
    {
        return ['order_type' => 'required|in:eat_in,takeaway', 'promo' => 'nullable|string|max:40', 'points' => 'nullable|integer|min:0|max:1000000'] + StoreCheckout::basketRules();
    }

    /** Known once they signed in with their phone. */
    private function customer(Request $request): ?Customer
    {
        return null;
    }

    private function manager(Request $request, StaffPin $pins): User
    {
        $data = $request->validate(['user_id' => 'required|integer', 'pin' => 'required|digits_between:4,6']);

        return $pins->check($this->context->shop(), $data['user_id'], $data['pin'], StaffPin::MANAGER_ROLES);
    }

    /** @return list<array{id: int, name: string}> */
    private function managers(Shop $shop): array
    {
        return User::whereIn('role', StaffPin::MANAGER_ROLES)->where('is_active', true)->whereNotNull('pin_code')->orderBy('name')->get()
            ->filter(fn (User $user) => $user->canAccessShop($shop))->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->values()->all();
    }

    /** One kiosk cannot look at the orders of another. */
    private function find(string $uuid): KioskOrder
    {
        return KioskOrder::where('client_uuid', $uuid)->where('device_id', $this->device(request())->id)->first() ?? throw new PosException('This order does not exist.', 'unknown_order', 404);
    }

    private function checked(string $uuid): KioskOrder
    {
        $kiosk = $this->find($uuid);
        try {
            return $this->orders->check($kiosk);
        } catch (PaymentFailed $e) {
            report($e); // the kiosk asks again in a moment

            return $kiosk;
        }
    }

    /** @return array<string, mixed> */
    private function describe(KioskOrder $kiosk): array
    {
        $order = $kiosk->order;

        return [
            'uuid' => $kiosk->client_uuid,
            'state' => $kiosk->state,
            // Tells a refused card from a payment that was stopped.
            'declined' => $kiosk->payment_state === 'declined',
            'total' => $kiosk->chargePence(),
            'order_no' => $order?->order_no,
            'receipt' => $order ? Receipt::for($order) : null,
        ];
    }

    private function device(Request $request): Device
    {
        return $request->attributes->get('device');
    }
}
