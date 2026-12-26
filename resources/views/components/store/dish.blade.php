<dialog class="dialog dish" x-ref="dish" aria-labelledby="dish-title" x-on:click.self="$refs.dish.close()">
    <template x-if="item && row">
        <div class="dish-inner">
            <button type="button" class="close floating" x-on:click="$refs.dish.close()" aria-label="Close"><i class="ri-close-line"></i></button>
            <div class="dialog-body">
                <img class="dish-photo" x-show="item.image" x-bind:src="item.image" x-bind:alt="item.name">
                <h2 id="dish-title" x-text="item.name"></h2>
                <p class="dish-price" x-text="money(item.takeaway)"></p>
                <p x-show="item.description" x-text="item.description"></p>
                <x-store.options item="item" target="row" />
                <template x-for="slot in item.slots" x-bind:key="slot.id">
                    <div>
                        <fieldset class="options">
                            <legend><span x-text="slot.quantity > 1 ? `${slot.name} (${slot.quantity} of the same)` : slot.name"></span></legend>
                            <template x-for="option in slot.options" x-bind:key="option.item_id">
                                <button type="button" class="option" x-on:click="pickOption(slot, option.item_id)" x-bind:aria-pressed="choiceFor(slot).item_id === option.item_id" x-bind:disabled="find(option.item_id).sold_out">
                                    <i class="tick round"></i><span x-text="find(option.item_id).name"></span>
                                    <span class="extra" x-text="find(option.item_id).sold_out ? 'Sold out' : (option.upcharge ? `+${money(option.upcharge)}` : '')"></span>
                                </button>
                            </template>
                        </fieldset>
                        <x-store.options item="find(choiceFor(slot).item_id)" target="choiceFor(slot)" />
                    </div>
                </template>
                <label class="field"><span>Note for the kitchen</span><input type="text" maxlength="150" x-model="row.notes" placeholder="For example: sauce on the side"></label>
                <p class="allergens"><b>Allergens:</b> <span x-text="allergensOf(row).join(', ') || 'none of the 14 listed allergens'"></span></p>
            </div>
            <div class="dialog-foot">
                <div class="stepper">
                    <button type="button" x-on:click="row.quantity = Math.max(1, row.quantity - 1)" aria-label="Fewer"><i class="ri-subtract-line"></i></button>
                    <output x-text="row.quantity"></output>
                    <button type="button" x-on:click="row.quantity = Math.min(99, row.quantity + 1)" aria-label="More"><i class="ri-add-line"></i></button>
                </div>
                <button type="button" class="btn grow" x-on:click="addRow()" x-bind:disabled="Boolean(problem())">
                    <span x-text="problem() ? `Choose: ${problem()}` : (row.uid ? 'Update' : 'Add to basket')"></span><b x-show="!problem()" x-text="money(rowTotal())"></b>
                </button>
            </div>
        </div>
    </template>
</dialog>
