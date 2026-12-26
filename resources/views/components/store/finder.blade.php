{{-- Location button and postcode box; results open in the shop picker. --}}
<form {{ $attributes->class(['finder']) }} x-on:submit.prevent="search()">
    <div class="finder-row">
        <label class="visually-hidden" for="{{ $id = 'pc-'.Str::random(5) }}">Postcode</label>
        <input id="{{ $id }}" type="text" x-model="near.postcode" placeholder="Your postcode" autocomplete="postal-code" autocapitalize="characters" maxlength="12">
        <button type="submit" class="btn" x-bind:disabled="near.busy">Find shops</button>
    </div>
    <button type="button" class="locate" x-on:click="useMyLocation()" x-bind:disabled="near.busy"><i class="ri-focus-3-line" aria-hidden="true"></i><span x-text="near.busy ? 'Looking...' : 'Use my location'">Use my location</span></button>
    <p class="form-error" x-show="near.error" x-text="near.error" x-cloak role="alert"></p>
</form>
