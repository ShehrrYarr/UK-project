<?php

namespace Database\Seeders;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\Shop;
use App\Models\Tenant;
use App\Payments\GatewayFactory;
use App\Payments\SimulatedGateway;
use App\Services\DeliveryService;
use App\Services\OnlineOrderService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Five days of online orders for the demo brand, made by the same services as real ones. Runs once. */
class DemoOrdersSeeder extends Seeder
{
    /** Name, email, phone, address, postcode. The first one has an account. */
    private const PEOPLE = [
        'CAM' => [['Mia Turner', 'mia@example.com', '07700 900201', '8 Example Road', 'NW1 8AB'], ['Ben Clarke', 'ben@example.com', '07700 900202', '21 Example Road', 'NW1 8AB']],
        'MAN' => [['Zara Ahmed', 'zara@example.com', '07700 900203', '3 Example Street', 'M1 1AE'], ['Lewis Grant', 'lewis@example.com', '07700 900204', '16 Example Street', 'M1 1AE']],
    ];

    private const BASKETS = [
        ['Classic Zinger Burger' => 2, 'Loaded Fries' => 1], ['Peri-Peri Chicken Wrap' => 1, 'Fries' => 1, 'Lemonade Can' => 1],
        ['Double Cheese Smash Burger' => 2, 'Fries' => 2], ['Peri-Peri Chicken Wrap' => 2, 'Soft Drink Can' => 2], ['Classic Zinger Burger' => 1, 'Double Cheese Smash Burger' => 1],
    ];

    /** Day => stars, words, shown on the storefront. */
    private const REVIEWS = [
        5 => [5, 'Still hot when it arrived and the fries were crisp.', true], 4 => [4, 'Great burger. A little slow on a Friday night.', true],
        3 => [2, 'My drink was missing.', false], 2 => [5, 'Best smash burger round here.', true],
    ];

    private CarbonImmutable $today;

    public function __construct(private OnlineOrderService $orders) {}

    public function run(TenantContext $context, GatewayFactory $gateways): void
    {
        $tenant = Tenant::where('slug', 'burger-craft-uk')->firstOrFail();
        $context->runAs($tenant, function () use ($gateways) {
            // Only with test payments, so a brand's real Stripe account is never touched.
            if (Customer::where('email', 'mia@example.com')->exists() || ! $gateways->current() instanceof SimulatedGateway) {
                return;
            }
            config(['mail.default' => 'array']); // nobody is told about made-up orders
            $this->today = now('Europe/London')->toImmutable();
            $mia = Customer::create(['name' => 'Mia Turner', 'phone' => '07700 900201', 'email' => 'mia@example.com', 'password' => 'password']);
            $mia->addresses()->create(['address_line1' => '8 Example Road', 'town' => 'London', 'postcode' => 'NW1 8AB', 'delivery_notes' => 'Blue door']);
            foreach (self::PEOPLE as $code => $people) {
                $shop = Shop::with(['hours', 'deliveryAreas'])->where('code', $code)->firstOrFail();
                foreach (range(5, 1) as $day) {
                    foreach ($people as $i => $person) {
                        $this->order($shop, $person, $day, $i, $person[1] === $mia->email ? $mia : null);
                    }
                }
            }
            Carbon::setTestNow();
        });
    }

    private function order(Shop $shop, array $person, int $day, int $i, ?Customer $customer): void
    {
        [$name, $email, $phone, $address, $postcode] = $person;
        $placed = $this->today->subDays($day)->setTime($i === 0 ? 12 : 18, 10 + $day * 7);
        Carbon::setTestNow($placed->utc());

        $delivery = ($day + $i) % 2 === 0;
        $quote = $delivery ? ['fee' => $shop->code === 'CAM' ? 0 : 150, 'min_order' => 1000, 'postcode' => $postcode, 'lat' => $shop->latitude, 'lng' => $shop->longitude] : null;
        $ids = MenuItem::where('shop_id', $shop->id)->pluck('id', 'name');
        $items = [];
        foreach (self::BASKETS[($day + $i) % count(self::BASKETS)] as $dish => $quantity) {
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
            $this->orders->accept($online, $shop->users()->where('role', UserRole::ShopAdmin)->firstOrFail());
        }
        $online = $online->fresh(['order']);

        Carbon::setTestNow($placed->addMinutes(35)->utc());
        if ($delivery) {
            $deliveries = app(DeliveryService::class);
            $deliveries->assign($online, $shop->users()->where('role', UserRole::Driver)->first());
            $deliveries->deliver($online);
        } else {
            $online->order->update(['status' => OrderStatus::Completed, 'completed_at' => now()]);
        }

        if ($i === 0 && $shop->code === 'CAM' && isset(self::REVIEWS[$day])) {
            [$rating, $comment, $shown] = self::REVIEWS[$day];
            Carbon::setTestNow($placed->addHours(2)->utc());
            Review::create(['shop_id' => $shop->id, 'online_order_id' => $online->id, 'name' => Review::shortName($name), 'rating' => $rating, 'comment' => $comment, 'is_shown' => $shown]);
        }
    }
}
