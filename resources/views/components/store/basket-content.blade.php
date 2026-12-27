<div class="basket-head">
    <h2>Your basket</h2>
    <button type="button" class="close" x-ref="basketClose" x-on:click="toggleBasket(false)" aria-label="Close basket"><i class="ri-close-line"></i></button>
</div>
<div class="basket-body">
    <button type="button" class="basket-shop" x-show="shop" x-on:click="toggleBasket(false); findShop()">
        <span><b x-text="shop?.name"></b><span x-text="shop && servicesText(shop)"></span></span><u>Change</u>
    </button>
    <p class="basket-empty" x-show="!cart.length">Nothing here yet. Pick something from the menu.</p>
    <ul class="basket-lines">
        <template x-for="row in cart" x-bind:key="row.uid">
            <li>
                <div class="line-top"><button type="button" class="line-name" x-on:click="toggleBasket(false); open(row.item_id, row)" x-text="find(row.item_id).name"></button><b x-text="money(priceRow(row)?.amount ?? 0)"></b></div>
                <p x-show="describe(row)" x-text="describe(row)"></p>
                <div class="stepper small">
                    <button type="button" x-on:click="change(row, -1)" x-bind:aria-label="`Fewer ${find(row.item_id).name}`"><i x-bind:class="row.quantity === 1 ? 'ri-delete-bin-line' : 'ri-subtract-line'"></i></button>
                    <output x-text="row.quantity"></output>
                    <button type="button" x-on:click="change(row, 1)" x-bind:aria-label="`More ${find(row.item_id).name}`"><i class="ri-add-line"></i></button>
                </div>
            </li>
        </template>
    </ul>
</div>
<div class="basket-foot" x-show="cart.length">
    <dl class="sums">
        <div><dt>Subtotal</dt><dd x-text="money(totals().subtotal)"></dd></div>
        <template x-for="fee in totals().fees" x-bind:key="fee.id"><div><dt x-text="fee.name"></dt><dd x-text="money(fee.gross)"></dd></div></template>
        <div class="total"><dt>Total</dt><dd x-text="money(totals().total)"></dd></div>
    </dl>
    <p class="hint" x-show="isOpen()" x-text="shop?.delivery.on ? 'Choose delivery or pickup at checkout. A delivery fee may apply.' : 'This shop offers pickup only.'"></p>
    <p class="form-error" x-show="shop && !isOpen()" x-text="shop && `${shop.name} is not taking orders right now. ${servicesText(shop)}.`"></p>
    <a class="btn wide" x-bind:href="urls.checkout" x-show="isOpen()" wire:navigate>Go to checkout</a>
</div>
