<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\UserRole;
use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\ShopStock;
use App\Models\StripeAccount;
use App\Models\Till;
use App\Payments\GatewayFactory;
use App\Services\RefundService;
use App\Services\ShiftService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** Several Stripe accounts in one brand: who may set them up, and whose money goes where. */
class StripeAccountTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    /** @var array<string, array<string, mixed>> payments by secret key and id, as Stripe would keep them */
    private array $stripe = [];

    /** @var list<string> what Stripe was asked to do: "key action id" */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        Http::fake(function (Request $request) {
            if (! str_starts_with($request->url(), 'https://api.stripe.com/v1/')) {
                return null;
            }
            $key = substr($request->header('Authorization')[0], strlen('Bearer '));
            if (str_contains($key, 'wrong')) {
                return Http::response(['error' => ['message' => 'Invalid API Key provided']], 401);
            }
            $path = explode('/', parse_url($request->url(), PHP_URL_PATH));
            if ($path[2] === 'refunds') {
                $this->asked[] = "{$key} refund {$request['payment_intent']}";

                return isset($this->stripe[$key][$request['payment_intent']]) ? Http::response(['id' => 're_1']) : Http::response(['error' => ['message' => 'No such payment_intent']], 404);
            }
            if (! isset($path[3])) {
                if ($request->method() === 'GET') {
                    return Http::response(['data' => []]);
                }
                $id = "pi_{$key}_".(count($this->stripe[$key] ?? []) + 1);

                return Http::response($this->stripe[$key][$id] = ['id' => $id, 'client_secret' => "{$id}_secret", 'amount' => (int) $request['amount'], 'status' => 'requires_payment_method']);
            }
            if (! isset($this->stripe[$key][$path[3]])) {
                return Http::response(['error' => ['message' => 'No such payment_intent']], 404);
            }
            if (isset($path[4])) {
                $this->asked[] = "{$key} {$path[4]} {$path[3]}";
                $this->stripe[$key][$path[3]]['status'] = $path[4] === 'capture' ? 'succeeded' : 'canceled';
            }

            return Http::response($this->stripe[$key][$path[3]]);
        });
    }

    private function account(string $name): StripeAccount
    {
        $key = strtolower($name);

        return StripeAccount::create(['name' => $name, 'credentials' => ['public_key' => "pk_test_{$key}", 'secret_key' => "sk_test_{$key}", 'webhook_secret' => "whsec_{$key}"]]);
    }

    /** A second branch with the same burger. */
    private function branch(string $code): Shop
    {
        $shop = $this->makeShop($code, ['online_enabled' => true, 'collection_enabled' => true, 'pay_on_collection' => true, 'accept_minutes' => 5]);
        foreach (range(1, 7) as $day) {
            ShopHours::create(['shop_id' => $shop->id, 'service' => 'collection', 'weekday' => $day, 'opens' => '00:00', 'closes' => '00:00']);
        }
        ShopStock::create(['shop_id' => $shop->id, 'ingredient_id' => $this->beef->id, 'quantity' => '1000']);

        return $shop;
    }

    /** The customer pays on their own device. */
    private function payAtStripe(OnlineOrder $online): void
    {
        $key = $online->stripeAccount->credentials['secret_key'];
        $this->stripe[$key][$online->payment_ref]['status'] = 'requires_capture';
    }

    private function orderAt(Shop $shop, array $changes = []): OnlineOrder
    {
        $item = $shop->is($this->shop) ? $this->burger : ($shop->menuItems()->first() ?? $this->makeMenuItem($shop, 'Burger', [$this->beef->id => '100']));
        $this->postJson('/grill-house/choose-shop-online', ['shop_id' => $shop->id])->assertOk();
        $token = $this->send($this->basket($changes + ['shop_id' => $shop->id, 'payment' => 'card', 'items' => [['item_id' => $item->id, 'quantity' => 2, 'modifiers' => [], 'choices' => []]]]))->assertOk()->json('token');

        return OnlineOrder::where('token', $token)->sole();
    }

    private function webhook(StripeAccount $to, string $ref, string $secret, string $brand = 'grill-house'): int
    {
        $body = json_encode(['type' => 'payment_intent.amount_capturable_updated', 'data' => ['object' => ['id' => $ref]]]);
        $time = now()->getTimestamp();

        return $this->call('POST', "/{$brand}/stripe/webhook/{$to->id}", server: ['HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret), 'CONTENT_TYPE' => 'application/json'], content: $body)->status();
    }

    public function test_each_branch_is_paid_into_its_own_account(): void
    {
        [$main, $north] = [$this->account('Main'), $this->account('North')];
        [$leeds, $york] = [$this->branch('LDS'), $this->branch('YRK')];
        $this->shop->update(['stripe_account_id' => $main->id]);
        $leeds->update(['stripe_account_id' => $north->id]);

        $first = $this->orderAt($this->shop);
        $this->get('/grill-house/checkout')->assertSee('pk_test_main')->assertDontSee('pk_test_north');
        $second = $this->orderAt($leeds);
        $this->get('/grill-house/checkout')->assertSee('pk_test_north')->assertDontSee('pk_test_main');
        $this->assertSame([[$main->id, 'pi_sk_test_main_1'], [$north->id, 'pi_sk_test_north_1']], [[$first->stripe_account_id, $first->payment_ref], [$second->stripe_account_id, $second->payment_ref]]);

        // A branch without an account takes no cards, and never borrows one from another branch.
        $this->assertNull(app(GatewayFactory::class)->forShop($york));
        $this->postJson('/grill-house/choose-shop-online', ['shop_id' => $york->id])->assertOk();
        $burger = $this->makeMenuItem($york, 'Burger', [$this->beef->id => '100']);
        $basket = fn (string $payment) => $this->basket(['shop_id' => $york->id, 'payment' => $payment, 'items' => [['item_id' => $burger->id, 'quantity' => 2, 'modifiers' => [], 'choices' => []]]]);
        $this->send($basket('card'))->assertStatus(422)->assertJson(['reason' => 'payment_method']);
        $this->send($basket('in_person'))->assertOk()->assertJson(['secret' => null]);
        $this->assertCount(2, $this->stripe);
    }

    public function test_an_order_stays_with_its_account_when_the_branch_changes_to_another(): void
    {
        [$main, $north] = [$this->account('Main'), $this->account('North')];
        $this->shop->update(['stripe_account_id' => $main->id]);
        $online = $this->orderAt($this->shop);
        $this->payAtStripe($online);
        $this->shop->update(['stripe_account_id' => $north->id]);
        $main->update(['is_active' => false]);

        // Each account has its own address and secret.
        $this->assertSame(400, $this->webhook($main, $online->payment_ref, 'whsec_north'));
        $this->assertSame(200, $this->webhook($north, $online->payment_ref, 'whsec_north'));
        $this->assertSame(OnlineOrderState::AwaitingPayment, $online->refresh()->state, 'Another account knows nothing about this order.');
        $this->assertSame(200, $this->webhook($main, $online->payment_ref, 'whsec_main'));
        $this->assertSame(OnlineOrderState::Placed, $online->refresh()->state);

        $online = $this->service()->accept($online, $this->admin);
        $this->assertSame('captured', $online->payment_state);
        $till = Till::create(['shop_id' => $this->shop->id, 'name' => 'Till 1', 'code' => 'T1', 'is_active' => true]);
        $line = $online->order->items()->whereNull('parent_id')->sole();
        app(RefundService::class)->refund($online->order, app(ShiftService::class)->open($till, $this->admin, '50.00'), [$line->id => 2], 'cash', 'Cold food', true, $this->admin, $this->admin);
        $this->assertSame(["sk_test_main capture {$online->payment_ref}", "sk_test_main refund {$online->payment_ref}"], $this->asked);
    }

    public function test_late_orders_of_two_accounts_are_released_together(): void
    {
        [$main, $north, $leeds] = [$this->account('Main'), $this->account('North'), $this->branch('LDS')];
        $this->shop->update(['stripe_account_id' => $main->id]);
        $leeds->update(['stripe_account_id' => $north->id]);
        $orders = [$this->orderAt($this->shop), $this->orderAt($leeds)];
        foreach ($orders as $online) {
            $this->payAtStripe($online);
            $this->getJson("/grill-house/order/{$online->token}/status")->assertOk();
        }
        $this->travel(10)->minutes();
        $this->service()->tend();
        $this->assertSame(['released', 'released'], array_map(fn (OnlineOrder $online) => $online->refresh()->payment_state, $orders));
        $this->assertSame(["sk_test_main cancel {$orders[0]->payment_ref}", "sk_test_north cancel {$orders[1]->payment_ref}"], $this->asked);
    }

    public function test_webhooks_of_other_brands_and_unknown_accounts_are_refused(): void
    {
        $main = $this->account('Main');
        $other = $this->context()->runAs($this->makeTenant('other-brand'), fn () => $this->account('Theirs'));
        $this->assertSame(404, $this->webhook($other, 'pi_1', 'whsec_theirs'));
        $this->assertSame(404, $this->webhook($main, 'pi_1', 'whsec_main', 'other-brand'));
        $this->post('/grill-house/stripe/webhook')->assertNotFound();
        $this->context()->set($this->tenant);
        $main->update(['credentials' => ['webhook_secret' => ''] + $main->credentials]);
        $this->assertSame(400, $this->webhook($main, 'pi_1', ''), 'Without a secret nothing is believed.');
    }

    public function test_only_the_super_admin_sets_up_accounts_and_keys_stay_secret(): void
    {
        $this->actingAs($this->admin)->get('/grill-house/settings?tab=payments')->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/grill-house/settings?tab=payments')->assertOk()->assertSee('Add your first one');

        $keys = ['name' => 'Main', 'public_key' => 'pk_test_abc1234', 'secret_key' => 'sk_test_wrong', 'webhook_secret' => ''];
        $page = Volt::test('tenant.stripe-accounts')->call('edit')->set('form', $keys)->call('save')->assertHasErrors('use')->set('use', 'some')->call('save')->assertHasErrors('form.secret_key')->assertSee('Invalid API Key');
        $page->set('form.secret_key', 'sk_live_hidden9876')->call('save')->assertHasErrors('form.secret_key');
        $page->set('form.secret_key', 'pk_test_abc1234')->call('save')->assertHasErrors('form.secret_key');
        $this->assertSame(0, StripeAccount::count());

        $page->set('form.secret_key', 'sk_test_hidden9876')->call('save')->assertHasNoErrors()->assertDontSee('sk_test_hidden9876')->assertSee('9876');
        $account = StripeAccount::sole();
        $page->assertSet('editing', $account->id)->assertSet('form.secret_key', '')->assertSee("/grill-house/stripe/webhook/{$account->id}")->assertSee('Test keys');
        $page->set('form.webhook_secret', 'whsec_mine')->call('save')->assertHasNoErrors();
        $this->assertSame(['public_key' => 'pk_test_abc1234', 'secret_key' => 'sk_test_hidden9876', 'webhook_secret' => 'whsec_mine'], collect($account->refresh()->credentials)->only('public_key', 'secret_key', 'webhook_secret')->sortKeys()->all());
        $this->assertStringNotContainsString('hidden9876', DB::table('stripe_accounts')->value('credentials'));
        $this->assertStringNotContainsString('credentials', $account->toJson());

        $page->call('edit')->set('use', 'some')->set('form', $keys)->call('save')->assertHasErrors('form.name');
        $page->set('form.name', 'Second')->set('form.secret_key', 'sk_test_other')->call('save')->assertHasErrors('form.public_key')->assertSee('already saved this account');
        $this->assertSame(1, StripeAccount::count());
    }

    public function test_an_account_is_given_its_branches_while_it_is_added(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        [$leeds, $york] = [$this->branch('LDS'), $this->branch('YRK')];
        $used = fn () => Shop::orderBy('id')->with('stripeAccount')->get()->map(fn (Shop $shop) => $shop->stripeAccount?->name)->all();
        $keys = fn (string $name) => ['name' => $name, 'public_key' => 'pk_test_'.strtolower($name), 'secret_key' => 'sk_test_'.strtolower($name), 'webhook_secret' => ''];

        // All branches, but not one that opens later.
        $page = Volt::test('tenant.stripe-accounts')->call('edit')->assertSet('use', '')->set('form', $keys('Main'))->set('use', 'all')->call('save')->assertHasNoErrors();
        $this->assertSame(['Main', 'Main', 'Main'], $used());
        $this->assertNull($this->branch('NEW')->refresh()->stripe_account_id);
        $main = StripeAccount::sole();

        // Two of them. The others are let go, and the list below follows.
        $page->call('edit', $main->id)->assertSet('use', 'some')->set('picked', [(string) $this->shop->id, (string) $leeds->id])->call('save')->assertHasNoErrors()->assertSet("branches.{$york->id}", '');
        $this->assertSame(['Main', 'Main', null, null], $used());

        // A branch is never taken away from another account, and then nothing at all is saved.
        $page->call('edit')->set('use', 'some')->assertSee('uses "Main"', false)->set('form', $keys('North'))->set('picked', [(string) $leeds->id, (string) $york->id])->call('save')->assertHasErrors('use');
        $page->set('use', 'all')->call('save')->assertHasErrors('use');
        $this->assertSame([1, ['Main', 'Main', null, null]], [StripeAccount::count(), $used()]);

        // Taken off the first one, it can have the second.
        $page->call('edit', $main->id)->set('picked', [(string) $this->shop->id])->call('save')->assertHasNoErrors();
        $page->call('edit')->set('form', $keys('North'))->set('use', 'some')->set('picked', [(string) $leeds->id, (string) $york->id])->call('save')->assertHasNoErrors();
        $this->assertSame(['Main', 'North', 'North', null], $used());

        // Another brand's branch cannot be ticked.
        $theirs = $this->context()->runAs($this->makeTenant('other-brand'), fn () => $this->makeShop('OTH'));
        $page->set('picked', [(string) $theirs->id])->call('save')->assertHasErrors('picked.0');
        $this->assertSame(['Main', 'North', 'North', null], $used());
    }

    public function test_choosing_accounts_for_branches(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        [$main, $north] = [$this->account('Main'), $this->account('North')];
        $leeds = $this->branch('LDS');
        $theirs = $this->context()->runAs($this->makeTenant('other-brand'), fn () => $this->account('Theirs'));

        $page = Volt::test('tenant.stripe-accounts')->assertSee('Customers cannot pay by card online')->call('useForAll', $main->id);
        $this->assertSame(0, Shop::whereNotNull('stripe_account_id')->count(), 'Nothing changes before it is saved.');
        $page->call('saveBranches')->assertHasNoErrors();
        $this->assertSame([$main->id, $main->id], [$this->shop->refresh()->stripe_account_id, $leeds->refresh()->stripe_account_id]);
        $page->set("branches.{$leeds->id}", (string) $north->id)->set("branches.{$this->shop->id}", '')->call('saveBranches')->assertHasNoErrors();
        $this->assertSame([null, $north->id], [$this->shop->refresh()->stripe_account_id, $leeds->refresh()->stripe_account_id]);

        $page->set("branches.{$leeds->id}", $theirs->id)->call('saveBranches')->assertHasErrors("branches.{$leeds->id}");
        $this->assertSame($north->id, $leeds->refresh()->stripe_account_id);
        foreach (['edit', 'toggle', 'delete', 'useForAll'] as $action) {
            try {
                Volt::test('tenant.stripe-accounts')->call($action, $theirs->id);
                $this->fail("{$action} reached another brand's account.");
            } catch (ModelNotFoundException) {
            }
        }
        $this->expectException(QueryException::class); // and the database itself refuses it
        $leeds->update(['stripe_account_id' => $theirs->id]);
    }

    public function test_an_account_in_use_can_be_turned_off_but_not_deleted(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        [$main, $spare] = [$this->account('Main'), $this->account('Spare')];
        $this->shop->update(['stripe_account_id' => $main->id]);
        $page = Volt::test('tenant.stripe-accounts')->call('delete', $main->id)->assertDispatched('toast', type: 'warning')->call('delete', $spare->id);
        $this->assertSame(['Main'], StripeAccount::pluck('name')->all());
        $page->call('toggle', $main->id)->assertSee('This account is off');
        $this->assertNull(app(GatewayFactory::class)->forShop($this->shop->refresh()));

        // The Shop Admin sees that cards are off, but not which account it is.
        $this->context()->setShop($this->shop);
        $this->actingAs($this->admin);
        Volt::test('shop.online')->assertSee('cannot pay by card online')->assertDontSee('pk_test_main');
        $main->update(['is_active' => true]);
        $this->context()->setShop($this->shop->refresh());
        Volt::test('shop.online')->assertSee('Test payments')->assertDontSee('pk_test_main');
    }

    public function test_new_keys_cannot_strand_a_payment_that_is_still_open(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        $main = $this->account('Main');
        $this->shop->update(['stripe_account_id' => $main->id]);
        $online = $this->orderAt($this->shop);
        $this->payAtStripe($online);
        $this->getJson("/grill-house/order/{$online->token}/status")->assertOk();
        $this->assertSame(OnlineOrderState::Placed, $online->refresh()->state);

        $page = Volt::test('tenant.stripe-accounts')->call('edit', $main->id);
        $live = ['name' => 'Main', 'public_key' => 'pk_live_new', 'secret_key' => 'sk_live_new', 'webhook_secret' => ''];
        $page->set('form', $live)->call('save')->assertHasErrors('form.secret_key')->assertSee('still being paid with the old keys');
        $this->assertSame('sk_test_main', $main->refresh()->credentials['secret_key']);

        $this->service()->reject($online, 'Too busy');
        $page->set('form', $live)->call('save')->assertHasNoErrors()->assertDispatched('toast', type: 'warning');
        $this->assertEquals(['public_key' => 'pk_live_new', 'secret_key' => 'sk_live_new', 'webhook_secret' => ''], $main->refresh()->credentials);

        // Renaming needs no keys.
        $page->call('edit', $main->id)->set('form.name', 'London')->call('save')->assertHasNoErrors();
        $this->assertSame(['London', 'sk_live_new'], [$main->refresh()->name, $main->credentials['secret_key']]);
    }

    public function test_the_app_gets_the_key_of_the_account_that_the_order_is_paid_to(): void
    {
        $main = $this->account('Main');
        $url = "/api/v1/store/grill-house/shops/{$this->shop->id}";
        $this->getJson("{$url}/menu")->assertOk()->assertJsonPath('checkout.gateway', null)->assertJsonPath('checkout.public_key', null)->assertJsonPath('checkout.test_mode', false);
        $this->shop->update(['stripe_account_id' => $main->id]);
        $this->getJson("{$url}/menu")->assertJsonPath('checkout.gateway', 'stripe')->assertJsonPath('checkout.public_key', 'pk_test_main')->assertJsonPath('checkout.test_mode', true);
        $basket = $this->basket(['payment' => 'card']);
        $this->postJson("{$url}/orders", $basket)->assertOk()->assertJson(['stage' => 'awaiting_payment', 'pay' => ['gateway' => 'stripe', 'public_key' => 'pk_test_main', 'secret' => 'pi_sk_test_main_1_secret', 'amount' => 1100]]);

        // The same request again, after the branch moved to another account.
        $this->shop->update(['stripe_account_id' => $this->account('North')->id]);
        $this->postJson("{$url}/orders", $basket)->assertOk()->assertJsonPath('pay.public_key', 'pk_test_main');
    }
}
