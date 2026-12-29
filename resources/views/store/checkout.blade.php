<x-store.layout :$s title="Checkout" quiet bodyClass="is-checkout">
    <div class="wrap checkout" x-data="checkout(@js($checkout))">
        <form class="checkout-form" x-on:submit.prevent="send()" x-show="cart.length" novalidate>
            <h1>Checkout</h1>

            @unless ($customer)
                <p class="account-hint"><a href="{{ route('store.login', ['next' => 'checkout']) }}">Log in</a> or <a href="{{ route('store.register', ['next' => 'checkout']) }}">create an account</a><template x-if="earns()"><span x-text="` and earn ${earns()} ${earns() === 1 ? 'point' : 'points'} with this order`"></span></template>. You can also order without one.</p>
            @endunless

            <section class="panel">
                <h2 id="service-title">Delivery or pickup?</h2>
                <div class="choices" role="group" aria-labelledby="service-title">
                    @foreach (['delivery' => 'Delivery', 'collection' => 'Pickup'] as $service => $label)
                        <button type="button" x-on:click="pick('{{ $service }}')" x-bind:disabled="! shop.{{ $service }}.open" x-bind:aria-pressed="service === '{{ $service }}'">
                            <i x-bind:class="service === '{{ $service }}' ? 'ri-checkbox-circle-fill' : 'ri-checkbox-blank-circle-line'" aria-hidden="true"></i>
                            <span><b>{{ $label }}</b> <small x-text="optionText('{{ $service }}')"></small></span>
                        </button>
                    @endforeach
                </div>
                <p class="form-error" x-show="! shop.delivery.open && ! shop.collection.open" x-cloak>{{ $s->shop->name }} is not taking orders right now.</p>
                <button type="button" class="basket-shop" x-on:click="findShop()">
                    <span><b x-text="service === 'collection' ? `Pick up from ${shop.name}` : `Your food comes from ${shop.name}`"></b><span>{{ collect([$s->shop->address, $s->shop->postcode])->filter()->implode(', ') }}</span></span><u>Change</u>
                </button>
                <template x-if="service === 'delivery'">
                    <div class="delivery-fields">
                        <div class="tip-row" role="group" aria-label="Your saved addresses" x-show="addresses.length">
                            <template x-for="address in addresses" x-bind:key="address.id"><button type="button" x-text="`${address.address_line1}, ${address.postcode}`" x-on:click="useAddress(address)" x-bind:aria-pressed="form.address_line1 === address.address_line1 && form.postcode === address.postcode"></button></template>
                        </div>
                        <div>
                            <x-store.input label="Postcode" name="postcode" autocomplete="postal-code" maxlength="10" x-on:input.debounce.0ms="postcodeTyped()" x-on:change="checkPostcode()" />
                            <p class="hint" role="status" x-text="deliveryText()"></p>
                        </div>
                        <x-store.input label="Address" name="address_line1" autocomplete="address-line1" />
                        <x-store.input label="Flat, building or business" name="address_line2" autocomplete="address-line2" optional />
                        <x-store.input label="Town or city" name="town" autocomplete="address-level2" />
                        <x-store.input label="Help the driver find you" name="delivery_notes" maxlength="255" placeholder="Blue door, ring twice" optional />
                    </div>
                </template>
            </section>

            <div class="after-choice" x-show="service" x-cloak>
            <section class="panel">
                <h2>Your details</h2>
                <x-store.input label="Name" name="name" autocomplete="name" maxlength="100" />
                <div class="field-row">
                    <x-store.input label="Phone" name="phone" type="tel" autocomplete="tel" maxlength="20" />
                    <x-store.input label="Email" name="email" type="email" autocomplete="email" />
                </div>
                <x-store.input label="Note for the kitchen" name="notes" maxlength="300" optional />
                <p class="hint">Allergic to something? Please also call the shop{{ $s->shop->phone ? " on {$s->shop->phone}" : '' }} before you order.</p>
            </section>

            <section class="panel">
                <h2>Payment</h2>
                @if ($checkout['gateway'])
                    <div class="segments" role="group" aria-label="How to pay" x-show="config.in_person[service]">
                        <button type="button" x-on:click="payment = 'card'" x-bind:aria-pressed="payment === 'card'">Pay now by card</button>
                        <button type="button" x-on:click="payment = 'in_person'" x-bind:aria-pressed="payment === 'in_person'" x-text="service === 'delivery' ? 'Pay on delivery' : 'Pay at the shop'"></button>
                    </div>
                @else
                    <p x-show="config.in_person[service]" x-text="service === 'delivery' ? 'You pay when your food arrives.' : 'You pay when you pick up your food.'"></p>
                    <p class="form-error" x-show="! config.in_person[service]" x-text="`This shop cannot take payments online for ${service === 'delivery' ? 'delivery' : 'pickup'} yet.`"></p>
                @endif

                @if ($checkout['gateway'])
                    <div x-show="payment === 'card'">
                        <fieldset class="tips" x-show="service === 'delivery'">
                            <legend>Tip your driver <small>Optional. All of it goes to the driver.</small></legend>
                            <div class="tip-row">
                                @foreach ([0 => 'No tip', 100 => '£1', 200 => '£2', 300 => '£3'] as $pence => $label)
                                    <button type="button" x-on:click="tip = {{ $pence }}; otherTip = ''" x-bind:aria-pressed="tip === {{ $pence }} && otherTip === ''">{{ $label }}</button>
                                @endforeach
                                <label><span class="visually-hidden">Another amount in pounds</span><input type="text" inputmode="decimal" placeholder="Other £" maxlength="5" x-model="otherTip" x-on:input="readTip()"></label>
                            </div>
                        </fieldset>
                        @if ($checkout['gateway'] === 'simulated')
                            <p class="test-card"><b>Test payment.</b> No card is needed and nothing is charged.@unless ($s->tenant->is_demo) Real cards work once {{ $s->tenant->name }} adds a Stripe account in Settings.@endunless</p>
                        @else
                            @if ($checkout['test_mode']) <p class="test-card"><b>Test payment.</b> No money is taken. Real cards do not work here; use one of Stripe's test cards.</p> @endif
                            <div x-ref="card" class="card-box" wire:ignore x-show="!cardFailed"></div>
                            <p class="form-error" role="alert" x-show="cardFailed" x-cloak>Card payments are not working right now. <span x-show="config.in_person[service]">Please choose the other way to pay.</span><span x-show="!config.in_person[service]">Please call the shop to order.</span></p>
                            <p class="hint" x-show="!cardFailed"><i class="ri-lock-2-line" aria-hidden="true"></i> Your card is handled by Stripe. You are charged only when the shop confirms your order.</p>
                        @endif
                    </div>
                @endif
            </section>

            @if ($checkout['promo_url'] || $checkout['points'])
                <section class="panel" x-show="config.promo_url || pointsToUse()">
                    <h2>Money off</h2>
                    @if ($checkout['promo_url'])
                        <div x-show="!promo">
                            <label class="field"><span>Promo code</span>
                                <span class="promo-row"><input type="text" name="promo" x-model="promoCode" maxlength="40" autocomplete="off" autocapitalize="characters" x-on:keydown.enter.prevent="applyPromo()" x-bind:aria-invalid="Boolean(errors.promo)" aria-describedby="e-promo">
                                <button type="button" class="btn plain" x-on:click="applyPromo()" x-bind:disabled="promoBusy">Apply</button></span></label>
                            <p class="form-error" id="e-promo" role="alert" x-show="errors.promo" x-text="errors.promo" x-cloak></p>
                        </div>
                        <div class="line-top" x-show="promo" x-cloak><span><b x-text="promo?.code"></b> <span x-text="promo?.text"></span><span class="form-error" x-show="promoShort()" x-text="` Spend ${money(promoShort())} more to use it.`"></span></span><button type="button" class="link" x-on:click="promo = null; promoCode = ''">Remove</button></div>
                    @endif
                    @if ($customer && $checkout['points'])
                        <label class="check" x-show="pointsToUse()"><input type="checkbox" x-model="usePoints"> <span x-text="`Use ${pointsToUse()} of your ${config.points.balance} points for ${money(pointsToUse() / config.points.step * config.points.pence)} off`"></span></label>
                    @endif
                </section>
            @endif

            <p class="form-error" role="alert" x-ref="problem" tabindex="-1" x-show="problem" x-cloak><span x-text="problem"></span> <button type="button" x-show="stale" x-on:click="location.reload()"><u>Reload this page</u></button></p>
            <button type="submit" class="btn wide pay-button" x-bind:disabled="! ready()"><span x-text="buttonText()">Place order</span></button>
            <p class="hint">By ordering you agree to our <a href="{{ route('store.legal', ['page' => 'terms']) }}" target="_blank">terms</a>. See how we use your details in our <a href="{{ route('store.legal', ['page' => 'privacy']) }}" target="_blank">privacy notice</a>.</p>
            </div>
        </form>

        <aside class="panel checkout-summary" x-show="cart.length" aria-label="Your order">
            <h2>Your order</h2>
            <ul class="basket-lines">
                <template x-for="row in cart" x-bind:key="row.uid"><li>
                    <div class="line-top"><span class="line-name" x-text="`${row.quantity} x ${find(row.item_id).name}`"></span><b x-text="money(priceRow(row)?.amount ?? 0)"></b></div>
                    <p x-show="describe(row)" x-text="describe(row)"></p>
                    <p x-show="allergensOf(row).length" x-text="`Contains: ${allergensOf(row).join(', ')}`"></p>
                </li></template>
            </ul>
            <dl class="sums">
                <div><dt>Subtotal</dt><dd x-text="money(totals().subtotal)"></dd></div>
                <div x-show="off().pence"><dt x-text="off().name"></dt><dd x-text="`-${money(off().pence)}`"></dd></div>
                <template x-for="fee in totals().fees" x-bind:key="fee.id"><div><dt x-text="fee.name"></dt><dd x-text="money(fee.gross)"></dd></div></template>
                <div x-show="service === 'delivery' && quote"><dt>Delivery</dt><dd x-text="quote?.fee ? money(quote.fee) : 'Free'"></dd></div>
                <div x-show="tipDue()"><dt>Driver tip</dt><dd x-text="money(tipDue())"></dd></div>
                <div class="total"><dt>Total</dt><dd x-text="money(totals().total + tipDue())"></dd></div>
            </dl>
            <p class="hint">Prices include VAT.@if ($customer) <span x-show="earns()" x-text="`You earn ${earns()} ${earns() === 1 ? 'point' : 'points'} with this order.`"></span>@endif</p>
            <button type="button" class="btn plain wide" x-on:click="toggleBasket(true)">Change your basket</button>
        </aside>

        <div class="checkout-empty" x-show="!cart.length" x-cloak>
            <h1>Your basket is empty</h1>
            <p>Pick something from the menu first.</p>
            <a class="btn" href="{{ route('store.menu') }}" wire:navigate>See the menu</a>
        </div>
    </div>
</x-store.layout>
