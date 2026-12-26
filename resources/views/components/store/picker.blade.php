@props(['s'])
<dialog class="dialog picker" x-ref="picker" aria-labelledby="picker-title" x-on:click.self="closePicker()">
    <div class="dialog-head">
        <h2 id="picker-title">Where are you ordering from?</h2>
        <button type="button" class="close" x-on:click="closePicker()" aria-label="Close"><i class="ri-close-line"></i></button>
    </div>
    <div class="dialog-body picker-body">
        <div>
            <div class="segments" role="group" aria-label="How do you want it?">
                <button type="button" x-on:click="near.service = 'collection'" x-bind:aria-pressed="near.service === 'collection'">Collection</button>
                <button type="button" x-on:click="near.service = 'delivery'" x-bind:aria-pressed="near.service === 'delivery'">Delivery</button>
            </div>
            <x-store.finder />
            <ul class="shop-list">
                <template x-for="(option, index) in nearShops()" x-bind:key="option.id">
                    <li>
                        <button type="button" class="shop-option" x-on:click="choose(option)" x-bind:disabled="near.busy || !canChoose(option)">
                            <span class="shop-name"><b x-text="option.name"></b>
                                <em x-show="index === 0 && near.from && canChoose(option) && nearShops().length > 1">Closest to you</em></span>
                            <span x-text="[option.address, option.postcode].filter(Boolean).join(', ')"></span>
                            <span class="shop-facts">
                                <span x-show="option.miles !== null" x-text="`${option.miles} miles away`"></span>
                                <span x-bind:class="option[near.service].open ? 'is-open' : 'is-closed'" x-text="option[near.service].text"></span>
                                <span x-show="near.service === 'delivery'" x-text="deliveryText(option)"></span>
                            </span>
                        </button>
                    </li>
                </template>
            </ul>
            <p x-show="!near.list.length">No shops are taking online orders at the moment.</p>
        </div>
        <div class="picker-map" x-ref="map" wire:ignore></div>
    </div>
</dialog>
