{{-- New online orders, on every page of the shop panel. It is moved by its header, and shrinks to a button. --}}
@props(['url'])
<div x-data="orderAlerts(@js($url))" x-cloak x-show="orders.length" x-bind:style="{ left: `${left}px`, top: `${top}px` }" x-on:focusin.stop id="order-alerts" class="position-fixed" style="z-index: 1090" role="region" aria-label="New online orders">
    <button type="button" class="btn btn-danger btn-lg shadow-lg" style="touch-action: none" x-show="shrunk" x-on:pointerdown="grab" x-on:click="dragged || open()">
        <i class="ri-notification-3-line me-1"></i><span x-text="title"></span><i class="ri-volume-mute-line ms-2" x-show="quiet"></i>
    </button>

    <div class="card mb-0 border border-danger shadow-lg" style="width: min(25rem, calc(100vw - 16px))" x-show="! shrunk">
        <div class="card-header hstack gap-2 p-3 bg-danger text-white user-select-none" style="cursor: move; touch-action: none" tabindex="0" aria-label="Drag to move, or use the arrow keys" x-on:pointerdown="grab" x-on:keydown="nudge">
            <i class="ri-draggable fs-5"></i>
            <strong class="flex-grow-1" x-text="title" aria-live="assertive"></strong>
            <button type="button" class="btn btn-sm btn-light" data-still x-on:click="toggleMute()"><i class="me-1" x-bind:class="quiet ? 'ri-volume-mute-line' : 'ri-volume-up-line'"></i><span x-text="quiet ? 'Muted' : 'Mute'"></span></button>
            <button type="button" class="btn btn-sm btn-light" data-still x-on:click="shrink()" aria-label="Shrink to a button"><i class="ri-subtract-line"></i></button>
        </div>
        <div class="alert alert-warning rounded-0 mb-0 p-2 px-3" x-show="blocked && ! quiet">Your browser is holding back the sound. Click anywhere on the page to turn it on.</div>
        <div class="overflow-auto" style="max-height: min(30rem, calc(100vh - 9rem))">
            <template x-for="order in orders" x-bind:key="order.id">
                <div class="p-3 border-bottom">
                    <div class="hstack justify-content-between gap-2 mb-2">
                        <div><span class="badge" x-bind:class="order.service === 'Delivery' ? 'bg-primary-subtle text-primary' : 'bg-info-subtle text-info'" x-text="order.service"></span> <span class="fw-semibold ms-1" x-text="order.name"></span></div>
                        <span class="fw-medium text-nowrap" x-bind:class="order.number ? 'text-success' : 'text-danger'" x-text="order.number ? `Accepted, ${order.number}` : `${minutesLeft(order)} min left`"></span>
                    </div>
                    <div class="text-muted mb-2" x-show="order.shop"><i class="ri-store-2-line me-1"></i><span x-text="order.shop"></span></div>
                    <template x-for="(line, i) in order.lines" x-bind:key="i">
                        <div class="mb-1">
                            <div class="fw-semibold" x-text="line.text"></div>
                            <template x-for="(detail, j) in line.details" x-bind:key="j"><div class="ps-3 text-muted" x-text="detail"></div></template>
                            <div class="ps-3 text-warning fw-medium" x-show="line.notes" x-text="line.notes"></div>
                        </div>
                    </template>
                    <div class="alert alert-warning p-2 my-2 fw-medium" x-show="order.notes" x-text="order.notes"></div>
                    <div class="text-muted"><i class="ri-phone-line me-1"></i><span x-text="order.phone"></span></div>
                    <div class="text-muted" x-show="order.address"><i class="ri-map-pin-line me-1"></i><span x-text="order.address"></span></div>
                    <div class="hstack justify-content-between fw-semibold my-2"><span x-text="order.payment"></span><span x-text="order.total"></span></div>

                    <template x-if="order.number">
                        <div class="hstack justify-content-between gap-2"><span class="text-muted" x-text="`${order.service === 'Delivery' ? 'Due' : 'Ready by'} ${order.due}`"></span>
                            <button type="button" class="btn btn-success" x-bind:disabled="busy" x-on:click="send(order, 'seen')">OK</button></div>
                    </template>
                    <template x-if="! order.number && rejecting !== order.id">
                        <div class="hstack gap-2">
                            <button type="button" class="btn btn-light-danger" x-bind:disabled="busy" x-on:click="rejecting = order.id; reason = ''">Reject</button>
                            <div class="input-group"><input type="number" class="form-control" min="5" max="240" step="5" x-bind:aria-label="`Minutes until ${order.service === 'Delivery' ? 'delivered' : 'ready'}`" x-model="minutes[order.id]"><span class="input-group-text">min</span>
                                <button type="button" class="btn btn-success" x-bind:disabled="busy" x-on:click="send(order, 'accept', { minutes: minutes[order.id] })">Accept</button></div>
                        </div>
                    </template>
                    <template x-if="! order.number && rejecting === order.id">
                        <form x-on:submit.prevent="send(order, 'reject', { reason })">
                            <div class="mb-2">The customer sees your reason, so keep it friendly.</div>
                            <div class="d-flex flex-wrap gap-2 mb-2">
                                @foreach (\App\Models\OnlineOrder::REJECT_REASONS as $text)
                                    <button type="button" class="btn btn-sm btn-light text-start" x-on:click="reason = @js($text)">{{ $text }}</button>
                                @endforeach
                            </div>
                            <input type="text" class="form-control mb-2" maxlength="200" required aria-label="Reason" x-model="reason">
                            <div class="hstack gap-2 justify-content-end"><button type="button" class="btn btn-light" x-on:click="rejecting = null">Back</button><button type="submit" class="btn btn-danger" x-bind:disabled="busy">Reject order</button></div>
                        </form>
                    </template>
                </div>
            </template>
        </div>
    </div>
</div>
