@component('layouts.app', ['title' => 'POS'])
<div data-root="{{ request()->getBaseUrl() }}" @if ($shop->online_enabled && $currentTenant->hasOnlineOrdering()) data-online="1" @endif x-data="pos(@js(parse_url(route('shop.pos', ['shop' => $shop->id]), PHP_URL_PATH)))" x-on:keydown.window.slash="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) { $event.preventDefault(); $refs.search?.focus(); }">
    {{-- Status bar --}}
    <div class="hstack flex-wrap gap-2 mb-3">
        <h4 class="mb-0 fw-semibold me-2">{{ $shop->name }}</h4>
        <span class="badge bg-light text-body" x-show="till" x-text="till?.name"></span>
        <span class="badge" x-bind:class="online ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger'" x-text="online ? 'Online' : 'Offline'"></span>
        <button type="button" class="badge border-0 bg-warning-subtle text-warning" x-cloak x-show="waiting.length" x-on:click="sync()" x-text="syncing ? 'Sending...' : `${waiting.length} to send`"></button>
        <div class="ms-auto hstack flex-wrap gap-2" x-cloak x-show="screen === 'sell'">
            <a href="{{ route('shop.online-orders', ['shop' => $shop->id]) }}" class="btn btn-success" x-show="online_waiting"><i class="ri-shopping-bag-3-line me-1"></i><span x-text="`${online_waiting} online`"></span></a>
            <button type="button" class="btn btn-light" x-on:click="showOrders()"><i class="ri-file-list-3-line me-1"></i>Orders</button>
            <button type="button" class="btn btn-light" x-on:click="showReport()"><i class="ri-safe-2-line me-1"></i>Shift</button>
            <button type="button" class="btn btn-light-primary" x-on:click="lockTill()"><i class="ri-user-shared-line me-1"></i><span x-text="operator?.name"></span></button>
        </div>
    </div>

    <div class="alert alert-warning" x-cloak x-show="loggedOut">You have been logged out. Sales are still saved on this till. <a href="{{ route('tenant.login') }}" class="alert-link">Log in again</a> to send them.</div>
    <template x-for="record in waiting.filter((r) => r.error)" x-bind:key="record.uuid">
        <div class="alert alert-danger">Sale <strong x-text="record.payload.order_no"></strong> (<span x-text="money(record.total)"></span>) was not accepted: <span x-text="record.error"></span> It stays on this till and is tried again.</div>
    </template>

    {{-- Not ready to sell yet --}}
    <div class="card" x-show="screen === 'loading'"><div class="card-body text-center py-10">
        <div class="spinner-border text-primary" x-show="! problem" role="status"><span class="visually-hidden">Loading</span></div>
        <p class="mb-0" x-cloak x-show="problem" x-text="problem"></p>
    </div></div>

    <div class="row justify-content-center" x-cloak x-show="screen === 'till'"><div class="col-lg-6"><div class="card">
        <div class="card-header"><h5 class="card-title mb-0">Which till is this device?</h5></div>
        <div class="card-body vstack gap-2">
            <template x-for="row in bundle?.tills || []" x-bind:key="row.id">
                <button type="button" class="btn btn-lg btn-light hstack justify-content-between" x-bind:disabled="busy || ({{ $currentTenant->is_demo ? 'false' : 'true' }} && row.device_id && row.device_id !== device)" x-on:click="linkTill(row)">
                    <span x-text="`${row.name} (${row.code})`"></span><span class="fs-12 text-muted" x-text="row.device_id ? '{{ $currentTenant->is_demo ? 'Take over' : 'Used on another device' }}' : 'Free'"></span>
                </button>
            </template>
            <p class="text-muted mb-0" x-show="! bundle?.tills.length">This shop has no active tills. A Shop Admin can add one in Tills and settings.</p>
        </div>
    </div></div></div>

    <div class="row justify-content-center" x-cloak x-show="screen === 'locked'" x-on:keydown.window="if (screen === 'locked' && lock.user) { if (/^\d$/.test($event.key)) press($event.key); else if ($event.key === 'Backspace') press('back'); else if ($event.key === 'Enter') { $event.preventDefault(); unlock(); } }"><div class="col-md-8 col-xl-5"><div class="card">
        <div class="card-header"><h5 class="card-title mb-0" x-text="lock.user ? lock.user.name : 'Who is on the till?'"></h5></div>
        <div class="card-body">
            <div class="row g-2" x-show="! lock.user">
                <template x-for="person in bundle?.staff || []" x-bind:key="person.id">
                    <div class="col-6"><button type="button" class="btn btn-lg btn-light w-100" x-on:click="lock.user = person; lock.pin = ''; lock.error = ''; $el.blur()"><span x-text="person.name"></span></button></div>
                </template>
                <p class="text-muted mb-0" x-show="! bundle?.staff.length">Nobody at this shop has a till PIN yet. Head office sets PINs on the Staff page.</p>
            </div>
            <div x-show="lock.user" class="text-center">
                <div class="fs-1 mb-2" style="min-height: 48px; letter-spacing: 8px" x-text="'•'.repeat(lock.pin.length)" aria-label="PIN"></div>
                <p class="text-danger" role="alert" x-show="lock.error" x-text="lock.error"></p>
                <div class="row g-2 mx-auto" style="max-width: 300px">
                    <template x-for="key in ['1', '2', '3', '4', '5', '6', '7', '8', '9']" x-bind:key="key"><div class="col-4"><button type="button" class="btn btn-lg btn-light w-100 py-3" x-on:click="press(key); $el.blur()" x-text="key"></button></div></template>
                    <div class="col-4"><button type="button" class="btn btn-lg btn-light w-100 py-3" aria-label="Delete" x-on:click="press('back'); $el.blur()"><i class="ri-delete-back-2-line"></i></button></div>
                    <div class="col-4"><button type="button" class="btn btn-lg btn-light w-100 py-3" x-on:click="press('0'); $el.blur()">0</button></div>
                    <div class="col-4"><button type="button" class="btn btn-lg btn-primary w-100 py-3" aria-label="Unlock" x-bind:disabled="lock.pin.length < 4 || busy" x-on:click="unlock()"><i class="ri-check-line"></i></button></div>
                </div>
                <button type="button" class="btn btn-link mt-3" x-on:click="lock.user = null; lock.pin = ''">Choose someone else</button>
            </div>
        </div>
    </div></div></div>

    <div class="row justify-content-center" x-cloak x-show="screen === 'closed'"><div class="col-md-8 col-xl-5"><form class="card" x-on:submit.prevent="openShift()">
        <div class="card-header"><h5 class="card-title mb-0">Open a shift</h5></div>
        <div class="card-body">
            <p class="text-muted">Count the cash in the drawer of <span x-text="till?.name"></span> before the first sale.</p>
            <label class="form-label" for="opening-cash">Cash in the drawer</label>
            <div class="input-group input-group-lg mb-4"><span class="input-group-text">£</span><input id="opening-cash" class="form-control" inputmode="decimal" placeholder="100.00" x-model="shiftForm.cash" autocomplete="off"></div>
            <button type="submit" class="btn btn-lg btn-primary w-100" x-bind:disabled="busy || ! online">Open shift</button>
            <p class="text-danger mt-2 mb-0" x-show="! online">Opening a shift needs a connection.</p>
            <button type="button" class="btn btn-link w-100 mt-2" x-on:click="lockTill()">Not <span x-text="operator?.name"></span>? Switch person</button>
        </div>
    </form></div></div>

    {{-- Selling --}}
    <div class="row g-4" x-cloak x-show="screen === 'sell'">
        <div class="col-lg-7 col-xxl-8">
            <input type="search" class="form-control form-control-lg mb-3" placeholder="Search the menu (press /)" aria-label="Search the menu" x-ref="search" x-model="search" x-on:keydown.enter.prevent="addFirst()" autocomplete="off">
            <div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-label="Categories">
                <button type="button" class="btn rounded-pill" x-bind:class="category === null ? 'btn-primary' : 'btn-light'" x-on:click="category = null">All</button>
                <template x-for="row in bundle?.menu.categories || []" x-bind:key="row.id">
                    <button type="button" class="btn rounded-pill" x-bind:class="category === row.id ? 'btn-primary' : 'btn-light'" x-on:click="category = row.id" x-text="row.name"></button>
                </template>
            </div>
            <div class="row g-3">
                <template x-for="item in items" x-bind:key="item.id">
                    <div class="col-6 col-md-4 col-xxl-3">
                        <button type="button" class="card h-100 w-100 text-start mb-0 p-0 overflow-hidden" x-on:click="add(item)">
                            <template x-if="item.image"><img x-bind:src="item.image" alt="" class="w-100 flex-shrink-0 object-fit-cover" style="height: 90px" loading="lazy"></template>
                            <template x-if="! item.image"><span class="w-100 flex-shrink-0 bg-light d-flex align-items-center justify-content-center text-muted" style="height: 90px"><i class="fs-1" x-bind:class="item.type === 'combo' ? 'ri-restaurant-2-line' : 'ri-restaurant-line'"></i></span></template>
                            <span class="d-block p-3 w-100">
                                <span class="d-block fw-medium text-body" x-text="item.name"></span>
                                <span class="d-block text-primary fw-semibold" x-text="money(item[cart.order_type])"></span>
                                <span class="d-block text-muted fs-12 text-truncate" x-show.important="item.allergens.length" x-text="`Contains: ${item.allergens.join(', ')}`" x-bind:title="item.allergens.join(', ')"></span>
                            </span>
                        </button>
                    </div>
                </template>
            </div>
            <p class="text-center text-muted py-8" x-show="! items.length">Nothing on the menu matches.</p>
        </div>

        <div class="col-lg-5 col-xxl-4">
            <div class="card position-sticky mb-0" style="top: 0">
                <div class="card-header">
                    <div class="btn-group w-100" role="group" aria-label="Order type">
                        <button type="button" class="btn btn-lg" x-bind:class="cart.order_type === 'eat_in' ? 'btn-primary' : 'btn-light'" x-on:click="cart.order_type = 'eat_in'">Eat-In</button>
                        <button type="button" class="btn btn-lg" x-bind:class="cart.order_type === 'takeaway' ? 'btn-primary' : 'btn-light'" x-on:click="cart.order_type = 'takeaway'">Takeaway</button>
                    </div>
                </div>
                <div class="card-body overflow-auto" style="max-height: 38vh">
                    <p class="text-center text-muted py-6 mb-0" x-show="! cart.items.length">Tap an item to start an order.</p>
                    <template x-for="(row, index) in cart.items" x-bind:key="index">
                        <div class="border-bottom pb-3 mb-3" x-data="{ get line() { return order?.lines[index] } }">
                            <div class="hstack gap-2">
                                <button type="button" class="btn btn-light icon-btn" x-bind:aria-label="`One less ${item(row.item_id)?.name}`" x-on:click="change(index, -1)"><i class="ri-subtract-line"></i></button>
                                <span class="fw-semibold text-center" style="min-width: 24px" x-text="row.quantity"></span>
                                <button type="button" class="btn btn-light icon-btn" x-bind:aria-label="`One more ${item(row.item_id)?.name}`" x-on:click="change(index, 1)"><i class="ri-add-line"></i></button>
                                <button type="button" class="btn btn-link text-body text-start flex-grow-1 p-1 fw-medium" x-on:click="customise(item(row.item_id), index)" x-text="item(row.item_id)?.name"></button>
                                <span class="fw-semibold" x-text="money(line?.amount)"></span>
                            </div>
                            <div class="fs-12 text-muted ps-2 pt-1">
                                <template x-for="part in line?.components || []"><div x-text="`${part.quantity} x ${part.name}${part.modifiers.length ? ` (${part.modifiers.map((m) => m.name).join(', ')})` : ''}`"></div></template>
                                <span x-text="(line?.modifiers || []).map((m) => m.name).join(', ')"></span>
                                <div class="text-warning" x-show="row.notes" x-text="row.notes"></div>
                            </div>
                        </div>
                    </template>
                </div>
                <div class="card-body border-top">
                    <div class="row g-2 mb-3">
                        <div class="col-6"><select class="form-select" aria-label="Discount" x-model.number="cart.discount_id">
                            <option value="">No discount</option>
                            <template x-for="row in bundle?.menu.discounts || []" x-bind:key="row.id"><option x-bind:value="row.id" x-bind:selected="row.id === cart.discount_id" x-text="`${row.name} (${rule(row)})`"></option></template>
                        </select></div>
                        <div class="col-6"><input class="form-control" maxlength="500" placeholder="Kitchen notes" aria-label="Kitchen notes" x-model="cart.notes"></div>
                    </div>
                    <template x-for="fee in extraFees" x-bind:key="fee.id">
                        <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" x-bind:id="`fee-${fee.id}`" x-bind:value="fee.id" x-model.number="cart.fee_ids"><label class="form-check-label" x-bind:for="`fee-${fee.id}`" x-text="`${fee.name} (${rule(fee)})`"></label></div>
                    </template>
                    <div class="text-danger mb-2" x-show="order?.error" x-text="order?.error"></div>
                    <template x-if="order && ! order.error"><div class="fs-13">
                        <div class="hstack justify-content-between"><span x-text="bundle.menu.prices_include_vat ? 'Subtotal' : 'Subtotal (ex VAT)'"></span><span x-text="money(order.subtotal)"></span></div>
                        <div class="hstack justify-content-between text-success" x-show="order.discount"><span x-text="order.discount_name"></span><span x-text="money(-order.discount)"></span></div>
                        <template x-for="fee in order.fees" x-bind:key="fee.id"><div class="hstack justify-content-between"><span x-text="fee.name"></span><span x-text="money(bundle.menu.prices_include_vat ? fee.gross : fee.net)"></span></div></template>
                        <template x-for="vat in order.vat_lines" x-bind:key="vat.rate"><div class="hstack justify-content-between text-muted"><span x-text="`${bundle.menu.prices_include_vat ? 'Includes VAT' : 'VAT'} ${vat.rate / 100}% on ${money(vat.net)}`"></span><span x-text="money(vat.vat)"></span></div></template>
                    </div></template>
                    <div class="hstack justify-content-between fs-4 fw-bold my-3"><span>Total</span><span x-text="money(order?.total)"></span></div>
                    <div class="hstack gap-2">
                        <button type="button" class="btn btn-lg btn-light-danger" aria-label="Clear order" x-bind:disabled="! cart.items.length || busy" x-on:click="clearCart()"><i class="ri-delete-bin-line"></i></button>
                        <button type="button" class="btn btn-lg btn-light-primary" x-show="bundle?.menu.allow_pay_later && cart.order_type === 'eat_in'" x-bind:disabled="! order || order.error || busy || ! online" x-on:click="submit([])">Pay later</button>
                        <button type="button" class="btn btn-lg btn-primary flex-grow-1" x-bind:disabled="! order || !! order.error || busy" x-on:click="startPay()">Pay</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Options for an item or a meal --}}
    <x-ui.modal id="options" title="Options" size="lg">
        <template x-if="pick"><div>
            <h5 class="mb-4" x-text="pick.item.name"></h5>
            <x-pos.modifiers item="pick.item" target="pick.row" />
            <template x-for="(slot, number) in pick.item.slots" x-bind:key="slot.id">
                <div class="mb-4 border-bottom pb-3" x-data="{ get choice() { return pick.row.choices[number] } }">
                    <div class="fw-semibold mb-2" x-text="slot.quantity > 1 ? `${slot.name} (${slot.quantity})` : slot.name"></div>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <template x-for="option in slot.options" x-bind:key="option.item_id">
                            <button type="button" class="btn btn-lg" x-bind:class="choice.item_id === option.item_id ? 'btn-primary' : 'btn-light'" x-on:click="choose(choice, option)">
                                <span x-text="item(option.item_id)?.name"></span><span x-show="option.upcharge" x-text="` +${money(option.upcharge)}`"></span>
                            </button>
                        </template>
                        <span class="text-danger" x-show="! slot.options.length">Nothing available for this choice.</span>
                    </div>
                    <x-pos.modifiers item="item(choice.item_id)" target="choice" />
                </div>
            </template>
            <label class="form-label" for="line-notes">Note for the kitchen</label>
            <input id="line-notes" class="form-control" maxlength="255" x-model="pick.row.notes">
            <p class="text-muted fs-12 mt-3 mb-0" x-show="picked?.allergens?.length || picked?.components?.some((c) => c.allergens.length)" x-text="`Contains: ${[...new Set([...(picked?.allergens || []), ...(picked?.components || []).flatMap((c) => c.allergens)])].join(', ')}`"></p>
        </div></template>
        <x-slot:footer>
            <span class="me-auto text-danger" x-text="picked?.error"></span>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-lg btn-primary" x-bind:disabled="! picked || !! picked.error" x-on:click="savePick()"><span x-text="pick?.index === null ? 'Add' : 'Save'"></span> <span x-text="picked?.amount !== undefined ? money(picked.amount) : ''"></span></button>
        </x-slot:footer>
    </x-ui.modal>

    {{-- Payment --}}
    <x-ui.modal id="pay" title="Take payment">
        <template x-if="pay"><div>
            <div class="text-center mb-4"><div class="text-muted" x-text="pay.existing ? `Order ${pay.existing.order_no}` : 'To pay'"></div><div class="fs-1 fw-bold" x-text="money(pay.due)"></div></div>
            <div class="btn-group w-100 mb-4" role="group" aria-label="Payment method">
                <template x-for="[key, name] in [['cash', 'Cash'], ['card', 'Card'], ['split', 'Split']]" x-bind:key="key"><button type="button" class="btn btn-lg" x-bind:class="pay.method === key ? 'btn-primary' : 'btn-light'" x-on:click="pay.method = key" x-text="name"></button></template>
            </div>
            <div x-show="pay.method === 'cash'">
                <label class="form-label" for="cash-received">Cash received</label>
                <div class="input-group input-group-lg mb-3"><span class="input-group-text">£</span><input id="cash-received" class="form-control" inputmode="decimal" autocomplete="off" x-bind:placeholder="(pay.due / 100).toFixed(2)" x-model="pay.cash" x-on:keydown.enter.prevent="takePayment()"></div>
                <div class="d-flex flex-wrap gap-2 mb-3"><template x-for="amount in quickCash" x-bind:key="amount"><button type="button" class="btn btn-lg btn-light" x-on:click="pay.cash = (amount / 100).toFixed(2)" x-text="amount === pay.due ? 'Exact' : money(amount)"></button></template></div>
                <div class="hstack justify-content-between fs-4 fw-semibold"><span>Change</span><span x-text="payments ? money(changeDue) : 'Not enough'"></span></div>
            </div>
            <p class="mb-0" x-show="pay.method === 'card'">Enter <strong x-text="money(pay.due)"></strong> on the card machine. Continue once it says approved.</p>
            <div x-show="pay.method === 'split'">
                <label class="form-label" for="cash-part">Part paid in cash</label>
                <div class="input-group input-group-lg mb-3"><span class="input-group-text">£</span><input id="cash-part" class="form-control" inputmode="decimal" autocomplete="off" x-model="pay.part" x-on:keydown.enter.prevent="takePayment()"></div>
                <div class="hstack justify-content-between fs-4 fw-semibold"><span>Rest on card</span><span x-text="payments ? money(payments[1]?.amount) : '-'"></span></div>
            </div>
        </div></template>
        <x-slot:footer>
            <div class="form-check form-switch me-auto"><input class="form-check-input" type="checkbox" id="auto-print" x-model="autoPrint"><label class="form-check-label" for="auto-print">Print receipt</label></div>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-lg btn-primary" x-bind:disabled="! payments || busy" x-on:click="takePayment()"><span class="spinner-border spinner-border-sm me-1" x-show="busy"></span>Paid</button>
        </x-slot:footer>
    </x-ui.modal>

    {{-- Shift --}}
    <x-ui.modal id="shift" title="Shift" size="lg">
        <template x-if="report"><div class="row g-4">
            <div class="col-md-6"><div class="border rounded overflow-auto" style="max-height: 55vh"><iframe class="w-100 bg-white" style="height: 53vh" title="X report" x-bind:srcdoc="usfmsPrint.page(usfmsPrint.shift(report))"></iframe></div></div>
            <div class="col-md-6">
                <h6>Cash in or out</h6>
                <div class="btn-group w-100 mb-2" role="group"><button type="button" class="btn" x-bind:class="shiftForm.type === 'out' ? 'btn-primary' : 'btn-light'" x-on:click="shiftForm.type = 'out'">Take out</button><button type="button" class="btn" x-bind:class="shiftForm.type === 'in' ? 'btn-primary' : 'btn-light'" x-on:click="shiftForm.type = 'in'">Put in</button></div>
                <div class="input-group mb-2"><span class="input-group-text">£</span><input class="form-control" inputmode="decimal" aria-label="Amount" placeholder="Amount" x-model="shiftForm.amount"></div>
                <input class="form-control mb-2" maxlength="255" aria-label="Reason" placeholder="Reason, such as milk or banking" x-model="shiftForm.reason">
                <button type="button" class="btn btn-light-primary w-100 mb-5" x-bind:disabled="busy" x-on:click="moveCash()">Record</button>
                <h6>Close the shift</h6>
                <div class="input-group mb-2"><span class="input-group-text">£</span><input class="form-control" inputmode="decimal" aria-label="Cash counted" placeholder="Cash counted in the drawer" x-model="shiftForm.cash"></div>
                <input class="form-control mb-2" maxlength="1000" aria-label="Notes" placeholder="Notes" x-model="shiftForm.notes">
                <button type="button" class="btn btn-danger w-100" x-bind:disabled="busy" x-on:click="closeShift()">Close shift and print Z report</button>
            </div>
        </div></template>
        <x-slot:footer>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            <button type="button" class="btn btn-primary" x-on:click="showPaper(usfmsPrint.page(usfmsPrint.shift(report)))"><i class="ri-printer-line me-1"></i>Print X report</button>
        </x-slot:footer>
    </x-ui.modal>

    {{-- Orders --}}
    <x-ui.modal id="orders" title="Orders" size="xl">
        <form class="input-group mb-3" x-on:submit.prevent="loadOrders()"><input type="search" class="form-control" placeholder="Order number, from any day" aria-label="Order number" x-model="orderSearch"><button type="submit" class="btn btn-primary">Search</button></form>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Order</th><th>Time</th><th>Type</th><th>Status</th><th class="text-end">Total</th><th></th></tr></thead>
            <tbody>
                <template x-for="row in orders" x-bind:key="row.id"><tr>
                    <td class="fw-medium" x-text="row.order_no"></td><td x-text="row.time"></td><td><span x-text="row.order_type"></span><div class="text-muted fs-12" x-text="row.online?.name"></div></td>
                    <td><span class="badge bg-info-subtle text-info text-capitalize" x-text="row.status"></span> <span class="badge text-capitalize" x-bind:class="{ unpaid: 'bg-danger-subtle text-danger', paid: 'bg-success-subtle text-success' }[row.payment_status] || 'bg-warning-subtle text-warning'" x-text="row.payment_status.replace('_', ' ')"></span></td>
                    <td class="text-end" x-text="money(row.total)"></td>
                    <td class="text-end text-nowrap">
                        <button type="button" class="btn btn-sm btn-primary" x-show="row.payment_status === 'unpaid' && row.status !== 'cancelled' && ! row.online?.by_card" x-on:click="startPay(row)">Pay</button>
                        <button type="button" class="btn btn-sm btn-light-danger" x-show="row.payment_status === 'unpaid' && row.status !== 'cancelled'" x-on:click="startRefund(row)">Cancel</button>
                        <button type="button" class="btn btn-sm btn-light-danger" x-show="['paid', 'partially_refunded'].includes(row.payment_status)" x-on:click="startRefund(row)">Refund</button>
                        <button type="button" class="btn btn-sm btn-light" x-on:click="reprint(row)">Receipt</button>
                    </td>
                </tr></template>
                <tr x-show="! orders.length"><td colspan="6" class="text-center text-muted py-6">No orders found.</td></tr>
            </tbody>
        </table></div>
    </x-ui.modal>

    {{-- Refund or cancel --}}
    <x-ui.modal id="refund" title="Refund or cancel">
        <template x-if="refund"><div>
            <h5 class="mb-3" x-text="`${refund.cancelling ? 'Cancel' : 'Refund'} order ${refund.order.order_no}`"></h5>
            <template x-if="! refund.cancelling"><div>
                <template x-for="line in refund.items" x-bind:key="line.id">
                    <div class="hstack gap-2 mb-2"><span class="flex-grow-1" x-text="line.name"></span>
                        <select class="form-select w-auto" x-bind:aria-label="`Refund how many ${line.name}`" x-model.number="line.quantity"><template x-for="n in line.left + 1" x-bind:key="n"><option x-bind:value="n - 1" x-bind:selected="n - 1 === line.quantity" x-text="n - 1"></option></template></select></div>
                </template>
                <p class="alert alert-info my-3" x-show="['online', 'kiosk'].includes(refund.method)">This was paid <span x-text="refund.method === 'online' ? 'online' : 'by card at the kiosk'"></span>, so the money goes back to the customer's card.</p>
                <div class="btn-group w-100 my-3" role="group" aria-label="Refund to" x-show="['cash', 'card'].includes(refund.method)"><button type="button" class="btn" x-bind:class="refund.method === 'cash' ? 'btn-primary' : 'btn-light'" x-on:click="refund.method = 'cash'">Cash from drawer</button><button type="button" class="btn" x-bind:class="refund.method === 'card' ? 'btn-primary' : 'btn-light'" x-on:click="refund.method = 'card'">Card machine</button></div>
            </div></template>
            <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="was-prepared" x-model="refund.prepared"><label class="form-check-label" for="was-prepared">The food was already made (counts as wastage)</label></div>
            <input class="form-control mb-3" maxlength="200" placeholder="Reason" aria-label="Reason" x-model="refund.reason">
            <div class="row g-2"><div class="col-7"><select class="form-select" aria-label="Approved by" x-model.number="refund.manager_id"><template x-for="person in managers" x-bind:key="person.id"><option x-bind:value="person.id" x-bind:selected="person.id === refund.manager_id" x-text="person.name"></option></template></select></div>
                <div class="col-5"><input type="password" class="form-control" inputmode="numeric" maxlength="6" autocomplete="off" placeholder="Manager PIN" aria-label="Manager PIN" x-model="refund.pin"></div></div>
        </div></template>
        <x-slot:footer>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Back</button>
            <button type="button" class="btn btn-danger" x-bind:disabled="busy" x-on:click="sendRefund()" x-text="refund?.cancelling ? 'Cancel order' : 'Refund'"></button>
        </x-slot:footer>
    </x-ui.modal>

    <x-ui.modal id="paper" title="Print">
        <iframe x-ref="paper" x-bind:srcdoc="paper" class="w-100 border rounded bg-white" style="height: 60vh" title="Print preview"></iframe>
        <x-slot:footer>
            <button type="button" class="btn btn-lg btn-light" data-bs-dismiss="modal">Done</button>
            <button type="button" class="btn btn-lg btn-primary" x-on:click="printPaper()"><i class="ri-printer-line me-1"></i>Print</button>
        </x-slot:footer>
    </x-ui.modal>
</div>
@endcomponent
