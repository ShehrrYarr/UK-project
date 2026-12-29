<?php

namespace Database\Seeders;

use App\Enums\OnlineOrderState;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\IngredientPack;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Payments\GatewayFactory;
use App\Payments\SimulatedGateway;
use App\Services\DeliveryService;
use App\Services\InventoryService;
use App\Services\MenuCatalog;
use App\Services\OnlineOrderService;
use App\Services\OrderPricer;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\RefundService;
use App\Services\ShiftService;
use App\Services\TransferService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Six days of trading for the demo brand and today so far, in the order it would have happened and through the same services as real
 * use: till and online orders, a midweek delivery, wastage and a refund. The open transfers and the draft purchase at
 * the end ask for what really ran low. Runs once.
 */
class DemoOrdersSeeder extends Seeder
{
    /** Name, email, phone, address, postcode. The first one has an account. */
    private const PEOPLE = [
        'CAM' => [['Mia Turner', 'mia@example.com', '07700 900201', '8 Example Road', 'NW1 8AB'], ['Ben Clarke', 'ben@example.com', '07700 900202', '21 Example Road', 'NW1 8AB']],
        'MAN' => [['Zara Ahmed', 'zara@example.com', '07700 900203', '3 Example Street', 'M1 1AE'], ['Lewis Grant', 'lewis@example.com', '07700 900204', '16 Example Street', 'M1 1AE']],
    ];

    /** Till baskets: dish, how many, extras, and for a meal the choice in each slot (a dish, or a dish with extras). */
    private const TILL = [
        [['Burger Meal', 1, [], ['Classic Zinger Burger', 'Fries', 'Soft Drink Can']], ['Chicken Bites', 1, ['Mayo']]],
        [['Classic Beef Burger', 1, ['No onions']], ['Cheeseburger', 1, ['Extra cheese']], ['Fries', 2, ['Ketchup']], ['Soft Drink Can'], ['Orange Can']],
        [['Double Cheese Smash Burger', 2], ['Loaded Fries'], ['Diet Cola Can', 2]],
        [['Peri-Peri Chicken Wrap'], ['Peri-Peri Chicken Burger', 1, ['No tomato']], ['Peri-Peri Fries', 2], ['Still Water', 2]],
        [['Chicken Tenders', 1, ['BBQ']], ['Onion Rings'], ['Lemonade Can'], ['BBQ Dip']],
        [['Classic Zinger Burger', 1, ['Turkey bacon']], ['Fries'], ['Cookies and Cream Shake'], ['Chocolate Chip Cookie', 2]],
        [['Wrap Meal', 2, [], ['Crispy Chicken Wrap', 'Fries', 'Diet Cola Can']], ['Chocolate Brownie', 2, ['Scoop of ice cream']]],
        [['Smoky BBQ Bacon Burger'], ['Mushroom Swiss Burger'], ['Sweet Potato Fries', 1, ['Garlic mayo']], ['Onion Rings'], ['Soft Drink Can', 2]],
        [['Family Box', 1, [], ['Cheeseburger', 'Classic Zinger Burger', 'BBQ Wings', 'Fries', 'Soft Drink Can']]],
        [['Kids Meal', 1, [], ['Mini Cheeseburger', 'Fries', 'Apple Juice']], ['Kids Meal', 1, [], ['Fish Fingers', 'Fries', 'Apple Juice']], ['Grilled Chicken Salad'], ['Latte', 1, ['Extra shot']]],
        [['Plant-Based Burger'], ['Falafel Wrap'], ['Peri-Peri Fries'], ['Apple Juice', 2]],
        [['BBQ Wings'], ['Buffalo Wings'], ['Cheesy Fries', 2], ['Garlic Mayo Dip', 2], ['Soft Drink Can', 2]],
        [['Crispy Fish Burger'], ['Halloumi Burger'], ['Fries'], ['Coleslaw', 2], ['Tea', 2], ['Strawberry Cheesecake']],
        [['Chicken Box Meal', 1, [], [['Chicken Tenders', 'Garlic mayo'], 'Peri-Peri Fries', 'Lemonade Can']], ['Churros'], ['Fish Fingers']],
        [['Korean Chicken Burger'], ['Buffalo Chicken Burger'], ['Mozzarella Sticks'], ['Strawberry Shake'], ['Chocolate Shake']],
        [['Triple Stack Burger'], ['Jalapeño Heat Burger'], ['Loaded Fries', 2], ['Soft Drink Can', 2]],
        [['Halloumi Salad'], ['Falafel Burger'], ['Side Salad'], ['Still Water', 2], ['Peri-Peri Dip']],
        [['Chicken Mayo Burger'], ['Cheeseburger Wrap'], ['Mini Cheeseburger'], ['Fries', 2], ['Cheese Dip'], ['Vanilla Shake'], ['Strawberry Sundae']],
    ];

    /** Online baskets by day, for each shop's first and second customer. */
    private const ONLINE = [
        [5 => ['Classic Zinger Burger' => 2, 'Loaded Fries' => 1], 4 => ['Cheeseburger' => 1, 'Smoky BBQ Bacon Burger' => 1, 'Onion Rings' => 1], 3 => ['Peri-Peri Chicken Wrap' => 1, 'Fries' => 1, 'Lemonade Can' => 1],
            2 => ['Double Cheese Smash Burger' => 2, 'Fries' => 2], 1 => ['Korean Chicken Burger' => 1, 'Sweet Potato Fries' => 1, 'Cookies and Cream Shake' => 1]],
        [5 => ['Plant-Based Burger' => 1, 'Falafel Wrap' => 1, 'Peri-Peri Fries' => 1], 4 => ['BBQ Wings' => 2, 'Cheesy Fries' => 1, 'Garlic Mayo Dip' => 1], 3 => ['Peri-Peri Chicken Burger' => 2, 'Diet Cola Can' => 2],
            2 => ['Halloumi Burger' => 1, 'Peri-Peri Chicken Wrap' => 1, 'Churros' => 1], 1 => ['Mushroom Swiss Burger' => 1, 'Classic Beef Burger' => 1, 'Chocolate Brownie' => 2]],
    ];

    /** Day => stars, words, shown on the storefront. */
    private const REVIEWS = [
        5 => [5, 'Still hot when it arrived and the fries were crisp.', true], 4 => [4, 'Great burger. A little slow on a Friday night.', true],
        3 => [2, 'My drink was missing.', false], 2 => [5, 'Best smash burger round here.', true],
    ];

    /** Day => ingredient, amount, reason, thrown away in both shops at closing time. */
    private const WASTE = [5 => ['Lettuce', '350', 'Spoiled'], 3 => ['Brioche Bun', '4', 'Dropped or damaged'], 2 => ['Fries', '900', 'Overcooked'], 1 => ['Tomato', '400', 'Spoiled']];

    private CarbonImmutable $today;

    private Tenant $tenant;

    /** @var list<array{CarbonImmutable, Closure}> */
    private array $events = [];

    /** @var array<int, array<string, mixed>> what each shop's till needs, by shop id */
    private array $tills = [];

    public function __construct(private TenantContext $context, private OnlineOrderService $orders, private InventoryService $inventory, private ShiftService $shifts) {}

    public function run(GatewayFactory $gateways): void
    {
        $this->tenant = Tenant::where('slug', 'burger-craft-uk')->firstOrFail();
        $this->context->runAs($this->tenant, function () use ($gateways) {
            // Only with test payments, so a brand's real Stripe account is never touched.
            if (Customer::where('email', 'mia@example.com')->exists() || ! $gateways->forShop(Shop::firstOrFail()) instanceof SimulatedGateway) {
                return;
            }
            config(['mail.default' => 'array']); // nobody is told about made-up orders
            $clock = Carbon::getTestNow();
            $this->today = CarbonImmutable::now('Europe/London');
            $mia = Customer::create(['name' => 'Mia Turner', 'phone' => '07700 900201', 'email' => 'mia@example.com', 'password' => 'password']);
            $mia->addresses()->create(['address_line1' => '8 Example Road', 'town' => 'London', 'postcode' => 'NW1 8AB', 'delivery_notes' => 'Blue door']);

            $shops = Shop::with(['hours', 'deliveryAreas'])->orderBy('id')->get();
            foreach ($shops as $shop) {
                $this->planTill($shop);
                foreach (self::PEOPLE[$shop->code] as $i => $person) {
                    foreach (range(5, 1) as $day) {
                        $this->at($day, $i === 0 ? 12 : 18, 10 + $day * 7, fn () => $this->online($shop, $person, $day, $i, $i === 0 && $shop->code === 'CAM' ? $mia : null));
                    }
                }
            }
            $this->at(3, 7, 30, fn () => $this->midweek($shops));

            usort($this->events, fn (array $a, array $b) => $a[0] <=> $b[0]); // keeps the order of events at the same minute
            foreach ($this->events as [$time, $event]) {
                Carbon::setTestNow($time->utc());
                $event();
            }
            Carbon::setTestNow($clock);
            foreach ($this->tills as $till) {
                $till['till']->update(['device_id' => null]); // free for the first real device
            }
            $this->reorder($shops);
        });
    }

    private function at(int $day, int $hour, int $minute, Closure $event): void
    {
        $this->events[] = [$this->today->subDays($day)->setTime($hour, $minute), $event];
    }

    /** Camden sells six baskets a day at the front counter and Manchester five, in one shift a day. */
    private function planTill(Shop $shop): void
    {
        $this->inShop($shop, function () use ($shop) {
            $till = Till::where('code', 'T1')->sole();
            $till->update(['device_id' => (string) Str::uuid()]);
            $this->tills[$shop->id] = ['till' => $till, 'cashier' => $this->staff($shop, UserRole::Cashier), 'catalog' => app(MenuCatalog::class)->current($shop)];
        });

        [$orders, $offset] = $shop->code === 'CAM' ? [6, 0] : [5, 7];
        for ($day = 6; $day >= 0; $day--) {
            // Today only has what would be finished by now.
            $sold = $day > 0 ? $orders : count(array_filter(range(0, $orders - 1), fn (int $i) => $this->today->setTime(11, 47 + $i * 95) < $this->today->subMinutes(15)));
            if ($sold === 0) {
                continue;
            }
            $this->at($day, 10, 30, fn () => $this->inShop($shop, fn () => $this->tills[$shop->id]['shift'] = $this->shifts->open($this->tills[$shop->id]['till'], $this->tills[$shop->id]['cashier'], '100.00')));
            for ($i = 0; $i < $sold; $i++) {
                $number = (6 - $day) * $orders + $i;
                $this->at($day, 11, 47 + $i * 95, fn () => $this->inShop($shop, fn () => $this->sell($shop, $number + $offset, $i + 1)));
            }
            if ($day === 2 && $shop->code === 'CAM') {
                $this->at($day, 13, 40, fn () => $this->inShop($shop, fn () => $this->refund($shop)));
            }
            // Today's shift ends after its last sale, so a visitor starts with a shift of their own.
            [$hour, $minute] = $day > 0 ? [22, 0] : [11, 47 + ($sold - 1) * 95 + 10];
            $this->at($day, $hour, $minute, fn () => $this->inShop($shop, fn () => $this->close($shop, $day)));
        }
    }

    private function sell(Shop $shop, int $number, int $orderOfDay): void
    {
        ['cashier' => $cashier, 'catalog' => $catalog, 'till' => $till, 'shift' => $shift] = $this->tills[$shop->id];
        $optional = array_column($catalog['data']['fees'], 'id');
        $type = $number % 3 === 0 ? 'eat_in' : 'takeaway';
        $cart = [
            'order_type' => $type, 'items' => array_map(fn (array $row) => $this->row($catalog['data'], $row), self::TILL[$number % count(self::TILL)]),
            'discount_id' => $number % 7 === 5 ? array_column($catalog['data']['discounts'], 'id', 'name')['Student 10%'] : null, 'fee_ids' => $number % 2 === 0 ? $optional : [],
        ];
        $total = app(OrderPricer::class)->price($catalog['data'], $cart)['total'];
        app(OrderService::class)->place($shop, $cart + [
            'uuid' => (string) Str::uuid(), 'device_id' => $till->device_id, 'shift_id' => $shift->id, 'order_no' => sprintf('T1-%04d', $orderOfDay),
            'menu_hash' => $catalog['hash'], 'offline' => false, 'placed_at' => now()->toIso8601String(), 'total' => $total,
            'payments' => [$number % 3 === 1 ? ['method' => 'cash', 'amount' => $total, 'tendered' => (int) ceil($total / 1000) * 1000] : ['method' => 'card', 'amount' => $total]],
        ], $cashier)->update(['status' => OrderStatus::Completed, 'completed_at' => now()->addMinutes(8)]);
    }

    /** @return array<string, mixed> a basket line as the till sends it */
    private function row(array $menu, array $row): array
    {
        [$name, $quantity, $extras, $choices] = $row + [1 => 1, 2 => [], 3 => []];
        $items = array_column($menu['items'], null, 'name');
        $item = $items[$name];

        return ['item_id' => $item['id'], 'quantity' => $quantity, 'modifiers' => $this->extras($menu, $item, $extras), 'choices' => array_map(function (array $slot, string|array $choice) use ($menu, $items) {
            [$dish, $extras] = is_array($choice) ? [$choice[0], array_slice($choice, 1)] : [$choice, []];

            return ['slot_id' => $slot['id'], 'item_id' => $items[$dish]['id'], 'modifiers' => $this->extras($menu, $items[$dish], $extras)];
        }, $item['slots'], $choices)];
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function extras(array $menu, array $item, array $names): array
    {
        $offered = collect($menu['groups'])->whereIn('id', $item['groups'])->flatMap(fn (array $group) => $group['modifiers'])->pluck('id', 'name');

        return array_map(fn (string $name) => $offered[$name], $names);
    }

    /** One dish came out wrong, so its food counts as wastage. */
    private function refund(Shop $shop): void
    {
        $order = Order::with('items')->where('order_source', OrderSource::Pos)->latest('id')->firstOrFail();
        app(RefundService::class)->refund($order, $this->tills[$shop->id]['shift'], [$order->items->whereNull('parent_id')->first()->id => 1],
            $order->payments()->value('method')->value, 'Wrong item made', true, $this->tills[$shop->id]['cashier'], $this->staff($shop, UserRole::ShopAdmin));
    }

    private function close(Shop $shop, int $day): void
    {
        $manager = $this->staff($shop, UserRole::ShopAdmin);
        if ([$name, $amount, $reason] = self::WASTE[$day] ?? null) {
            $this->inventory->recordWastage($shop, Ingredient::where('name', $name)->sole(), $amount, $reason, $manager);
        }
        /** @var Shift $shift */
        $shift = $this->tills[$shop->id]['shift'];
        $expected = $this->shifts->expectedCash($shift);
        // One evening the drawer was a little short.
        $this->shifts->close($shift, $this->tills[$shop->id]['cashier'], $day === 4 ? bcsub($expected, '2.50', 2) : $expected, $day === 4 ? 'Counted twice' : null);
    }

    private function online(Shop $shop, array $person, int $day, int $i, ?Customer $customer): void
    {
        [$name, $email, $phone, $address, $postcode] = $person;
        $placed = CarbonImmutable::now();

        $delivery = ($day + $i) % 2 === 0;
        $quote = $delivery ? ['fee' => $shop->code === 'CAM' ? 0 : 150, 'min_order' => 1000, 'postcode' => $postcode, 'lat' => $shop->latitude, 'lng' => $shop->longitude] : null;
        $ids = MenuItem::where('shop_id', $shop->id)->pluck('id', 'name');
        $items = [];
        foreach (self::ONLINE[$i][$day] as $dish => $quantity) {
            $items[] = ['item_id' => $ids[$dish], 'quantity' => $quantity, 'modifiers' => [], 'choices' => []];
        }
        $promo = $day === 5 ? PromoCode::firstWhere('code', 'WELCOME10') : null; // everyone's first order
        $priced = $this->orders->price($shop, $items, $quote);
        if ($promo) {
            $priced = $this->orders->price($shop, $items, $quote, ['name' => $promo->code, 'pence' => $promo->amount($priced['subtotal'])]);
        }

        $online = $this->orders->create($shop, [
            'uuid' => (string) Str::uuid(), 'service' => $delivery ? 'delivery' : 'collection', 'payment' => 'card', 'total' => $priced['total'], 'items' => $items, 'promo' => $promo?->code,
            'tip' => $delivery && $day % 2 === 0 ? 200 : 0, 'name' => $name, 'email' => $email, 'phone' => $phone, 'address_line1' => $address, 'town' => $shop->code === 'CAM' ? 'London' : 'Manchester',
        ], $quote, $customer);
        app(SimulatedGateway::class)->authorise($online->payment_ref);
        $online = $this->orders->confirmPayment($online)->refresh();
        if ($online->state === OnlineOrderState::Placed) {
            $this->orders->accept($online, $this->staff($shop, UserRole::ShopAdmin));
        }
        $online = $online->fresh(['order']);

        Carbon::setTestNow($placed->addMinutes(35));
        if ($delivery) {
            $deliveries = app(DeliveryService::class);
            $deliveries->assign($online, $shop->users()->where('role', UserRole::Driver)->first());
            $deliveries->deliver($online);
        } else {
            $online->order->update(['status' => OrderStatus::Completed, 'completed_at' => now()]);
        }

        if ($i === 0 && $shop->code === 'CAM' && isset(self::REVIEWS[$day])) {
            [$rating, $comment, $shown] = self::REVIEWS[$day];
            Carbon::setTestNow($placed->addHours(2));
            Review::create(['shop_id' => $shop->id, 'online_order_id' => $online->id, 'name' => Review::shortName($name), 'rating' => $rating, 'comment' => $comment, 'is_shown' => $shown]);
        }
    }

    /**
     * Fresh food arrives at new prices, which changes its average cost, and goes on to the shops. Manchester is two buns short.
     *
     * @param  Collection<int, Shop>  $shops
     */
    private function midweek(Collection $shops): void
    {
        $this->buy(DemoMenu::MIDWEEK, 'Midweek fresh order', true);
        $ids = Ingredient::pluck('id', 'name');
        foreach ($shops as $shop) {
            $transfer = app(TransferService::class)->save(null, $shop, collect(DemoMenu::TOP_UP)->mapWithKeys(fn (int $amount, string $name) => [$ids[$name] => (string) $amount])->all(), 'Midweek top-up', $this->owner());
            $this->inventory->dispatchTransfer($transfer, $this->owner());
            $buns = $transfer->items()->where('ingredient_id', $ids['Brioche Bun'])->sole();
            $this->inventory->receiveTransfer($transfer, $this->staff($shop, UserRole::ShopAdmin), $shop->code === 'MAN' ? [$buns->id => bcsub($buns->quantity, '2', 4)] : []);
        }
    }

    /**
     * Camden's order is on its way, Manchester's waits for approval, and head office has a draft purchase to finish.
     *
     * @param  Collection<int, Shop>  $shops
     */
    private function reorder(Collection $shops): void
    {
        $packs = IngredientPack::pluck('units_per_pack', 'ingredient_id');
        foreach ($shops as $shop) {
            // Half a pack of each ingredient the shop is low on.
            $low = $this->low(ShopStock::with('ingredient')->where('shop_id', $shop->id)->get())->map(fn (string $level, int $id) => (string) (int) ceil((int) $packs[$id] / 2));
            $low = $low->filter(fn (string $amount, int $id) => bccomp(WarehouseStock::where('ingredient_id', $id)->value('quantity') ?? '0', $amount, 4) >= 0);
            if ($low->isEmpty()) {
                continue;
            }
            $byShop = $shop->code !== 'CAM';
            $transfer = app(TransferService::class)->save(null, $shop, $low->all(), 'Running low', $byShop ? $this->staff($shop, UserRole::ShopAdmin) : $this->owner());
            if (! $byShop) {
                $this->inventory->dispatchTransfer($transfer, $this->owner());
            }
        }

        $names = Ingredient::pluck('name', 'id');
        $this->buy($this->low(WarehouseStock::with('ingredient')->get())->mapWithKeys(fn (string $level, int $id) => [$names[$id] => [2, null]])->all(), 'Low in the warehouse', false);
    }

    /** @return \Illuminate\Support\Collection<int, string> low-stock level by ingredient id */
    private function low(Collection $stocks): \Illuminate\Support\Collection
    {
        return $stocks->filter(fn (ShopStock|WarehouseStock $stock) => bccomp($stock->quantity, $stock->ingredient->low_stock_threshold, 4) <= 0)
            ->mapWithKeys(fn (ShopStock|WarehouseStock $stock) => [$stock->ingredient_id => $stock->ingredient->low_stock_threshold]);
    }

    /** One purchase for each supplier. @param  array<string, array{int, ?string}>  $wanted  packs and price by ingredient name; no price = the usual one */
    private function buy(array $wanted, string $notes, bool $receive): void
    {
        foreach (DemoMenu::INGREDIENTS as $supplier => $ingredients) {
            $lines = [];
            foreach (array_intersect_key($wanted, $ingredients) as $name => [$packs, $cost]) {
                $lines[] = DemoSeeder::line(Ingredient::where('name', $name)->sole(), (string) $packs, $cost ?? $ingredients[$name][4], (string) $ingredients[$name][5], $ingredients[$name][6]);
            }
            if ($lines === []) {
                continue;
            }
            $purchase = app(PurchaseService::class)->saveDraft(null, ['supplier_id' => Supplier::where('name', $supplier)->sole()->id, 'purchase_date' => now('Europe/London')->toDateString(), 'notes' => $notes], $lines, $this->owner());
            if ($receive) {
                $this->inventory->receivePurchase($purchase, $this->owner());
            }
        }
    }

    private function owner(): User
    {
        return User::where('role', UserRole::SuperAdmin)->sole();
    }

    private function staff(Shop $shop, UserRole $role): User
    {
        return $shop->users()->where('role', $role)->firstOrFail();
    }

    private function inShop(Shop $shop, Closure $callback): mixed
    {
        return $this->context->runAs($this->tenant, $callback, $shop);
    }
}
