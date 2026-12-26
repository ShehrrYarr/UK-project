<div class="basket-shade" x-show="basketOpen" x-transition.opacity x-on:click="toggleBasket(false)" x-cloak></div>
<aside class="basket" x-bind:class="basketOpen && 'open'" x-bind:inert="!basketOpen" aria-label="Your basket" x-on:keydown.escape.window="toggleBasket(false)">
    <x-store.basket-content />
</aside>
