# Design decisions

Agreed with the owner on 27 December 2026. Where this differs from the original brief, this file wins.

## Differences from the original brief

| Area | Brief | Decision |
|---|---|---|
| Menu | Shared by the tenant | Each shop has its own menu, recipes and modifiers; a new shop can copy another shop's menu |
| VAT | Eat-in and takeaway rates | One rate per menu item for both order types |
| Taxes | Super Admin only | Super Admin (brand-wide) and Shop Admin (own shop) can both create taxes and service fees |
| Staff | One `shop_id` per user | Staff can work at several shops (`shop_user`) |
| Shifts | One per user | One open shift per till; cashiers switch by PIN |
| Payments | `cash`, `card`, `mixed` | A split payment is one cash row and one card row |
| POS | Livewire only | Must work offline, so the POS page uses Alpine and browser storage and syncs later |

## Rules

- **Prices:** each shop chooses VAT included (default) or added on top.
- **Service fees:** percent or fixed; eat-in, takeaway or both; own VAT rate; automatic or optional.
- **Discounts:** presets created by the Shop Admin; cashiers can only pick from them.
- **Combos:** fixed price with choice slots and optional upcharges. The price is split across the chosen
  items by their normal price, so VAT is right when rates are mixed.
- **Modifiers:** groups with min/max choices. A `remove` modifier stops that ingredient being deducted.
- **Order timing:** kitchen and stock deduction happen on payment, or when placed for pay-later eat-in.
- **Out of stock:** sell and warn by default; a shop can block instead. Synced offline sales are always recorded.
- **Refunds:** full or partial, with a reason and a Shop Admin PIN; online only.
- **Transfers:** shops can request stock, record shortages and reject deliveries.
- **Purchasing:** packs convert to the ingredient's unit; cost is the weighted average ex VAT.
- **Expiry:** recorded on purchases with warnings; sales do not track batches.
- **Allergens:** the 14 UK allergens are set per ingredient and derived for menu items.
- **Offline:** the till takes orders and prints receipts and kitchen tickets; the kitchen screen pauses.
- **Kitchen:** one screen per shop. **Cards:** separate terminal. **Printing:** browser, 80mm.
- **Order details:** order number only; no table, customer name or tips.
- **GOD plans:** limits on shops and users, no billing. Deleted tenants are archived.

## Technical conventions

- **Money** is `DECIMAL(12,2)` in the database and whole pence in calculations. Never use floats.
- **Ingredient unit costs** are `DECIMAL(14,6)`, because 1 g costs a fraction of a penny.
- **Quantities** are `DECIMAL(14,4)` in the ingredient's own unit.
- **VAT** is rounded per line; receipt totals are the sum of the lines.
- **Times** are stored in UTC and shown in the tenant's timezone (`Europe/London`).
- **Tenant isolation:** models extend `TenantModel` or `ShopModel`. With no tenant set, a query throws
  instead of returning every tenant's rows. Composite foreign keys enforce the same rule in MySQL.
  Raw `DB::table()` queries skip the scope and must filter by `tenant_id` themselves.
- **Stock** changes only through `InventoryService`, which writes the `stock_movements` ledger.
- **Tables must be InnoDB.** WAMP defaults to MyISAM, so `config/database.php` sets the engine.

## Running the tests

Tests use a separate `usfms_testing` database, which is wiped on every run.

    php artisan test
