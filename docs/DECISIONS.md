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

## How the till works

- **Pages:** `/{slug}/shops/{shop}/pos` is a Blade/Alpine page (`pos.js`), not Livewire, because it has to sell
  without a connection. `public/pos-sw.js` keeps the page and its files; the menu is kept in IndexedDB.
- **First use needs a connection.** So do opening and closing a shift, refunds, paying an earlier order, and any
  manager's PIN. Without a connection the PIN is tried against each cashier's own check. Offline service workers also need HTTPS on a live server (`localhost` is exempt).
- **A paid sale is saved in the browser before it is sent** and removed once the server confirms it. The server
  stores each `client_uuid` once, so resending is safe. Clearing the browser's data loses unsent sales.
- **Prices** are calculated by `OrderPricer` (PHP) and `pricing.js` (the same rules). `PricingParityTest` compares
  them. An online sale is refused if the menu changed. An offline sale is kept, priced from the stored
  `menu_snapshots` version the till had, and gets a `review_reason` if the amount charged differs.
- **Offline orders** under 10 minutes old go to the kitchen screen marked "Paper ticket"; older ones are completed.
- **A till is linked to one device**, a browser or the app. A Shop Admin can unlink it in Tills and settings.
- **PINs:** cashiers' PINs are stored on the till as a salted hash, so they work offline. A short PIN can be guessed
  by someone who copies that data, so it only selects a cashier. Managers' PINs are checked only on the server,
  with five tries per five minutes.
- **Refunds** are made at the till. Service fees go back only when everything is refunded.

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

To run files side by side, give each process its own `DB_DATABASE` and `VIEW_COMPILED_PATH`.

## Online ordering

Agreed with the owner on 27 December 2026.

| Area | Decision |
|---|---|
| Orders | Pickup and delivery, as soon as possible only. Each shop switches either on or off. Customers pick a shop first and choose delivery or pickup at checkout, with nothing selected for them. An option that is off or closed is greyed out with the reason. A postcode the shop does not reach gets an error. The code and database call pickup `collection` |
| Choosing a shop | Browser location, postcode or picking by hand, from a list and map, nearest first |
| Delivery area | Each shop uses distance bands or postcodes, each with a fee and a minimum order |
| Delivery | Own drivers (Driver role; staff can update orders too) and Uber Direct with the brand's own keys |
| Payment | Card through the brand's own Stripe accounts, one for all branches or different ones (Phase 29); each shop can also allow paying in person |
| Customers | Guest checkout with an optional account |
| Menu | The shop's own menu at its takeaway price; an item can be hidden online or have an online price |
| New orders | Each shop accepts automatically or by hand |
| Updates | Tracking page and email; SMS when the brand adds its own Twilio keys |
| Extras | Promo codes, reviews, driver tips, and loyalty points shared by a brand's shops (online only) |
| Design | Seven templates with their own front page and menu; basket, checkout and tracking are shared |
| Control | Online ordering is part of a GOD plan. Tenants without a plan have everything |

The storefront has its own styles. Admin, POS and kitchen pages stay pure Herozi.

### Addresses

- On the platform a brand lives at `/{slug}`. GOD can give it a domain. Once "Domain is live" is on, `/{slug}/...`
  redirects there, and `burgerking.com/...` serves the storefront and every login of that brand.
- `ServeBrandDomain` does this by adding the slug to the incoming path and leaving it out of every link, so
  routes and controllers only know one form. The GOD panel does not exist on a brand's domain.
- Impersonation stays on the platform address, because that is where the GOD session is.
- The app can run in a subfolder such as `/ufms`. `/ufms` itself is the front page with the demo.

### Locations

- Postcodes are looked up with postcodes.io (free, no key) and cached for 90 days. Only the postcode is sent.
- Distances are straight lines. A shop that lists postcodes keeps working when the lookup service is down.
- Map tiles default to OpenStreetMap, which is for light use. Set `MAP_TILE_URL` to a provider before going live.

### Orders and card payments

- A checkout is stored in `online_orders`. Only when the shop accepts it does it become a row in `orders`, which deducts
  stock and shows it in the kitchen. Online orders are numbered `W-0001` and up, per shop and day.
- The server prices every basket again and refuses it when the total differs from what the customer saw.
- Cards are reserved at checkout, charged on acceptance and released when an order is rejected or runs out of time.
- Refunds are made at the till like any other, but always go back to the card. The tip goes back with a full refund.
- **New order popup:** Shop Admins and cashiers get it on every page, for the shops they work in; the Super Admin, kitchen and
  drivers do not. It can be dragged and shrunk, and rings every 4 seconds until the order is accepted or rejected, or someone
  presses Mute, which lasts until the next new order. Automatically accepted orders ring until one person presses OK
  (`online_orders.seen_at`). It uses plain requests, so it can never reload the till.
- `php artisan online:tend` closes orders that ran out of time and repeats card payments that were interrupted.
  The live server must run `php artisan schedule:run` every minute.
- While a brand has no Stripe account at all, development uses a simulated card payment. It only exists when `APP_ENV` is `local` or `testing`,
  so the live server must have `APP_ENV=production`. The demo brand is the one exception.
- Stripe, courier and SMS keys are stored encrypted with `APP_KEY`. Keep that key safe: without it they must be entered again.

### Delivery and messages (Phase 11)

- **Drivers** log in at the brand's normal staff login and see only the orders given to them. Staff can do every step for them from Online orders.
- **"On its way" completes the kitchen order.** Delivered is recorded separately, on the online order.
- **Couriers** can only take orders already paid online, because a courier cannot collect cash. Staff see the price before booking. The customer's tip is passed on to the courier.
- **Uber Direct** uses the brand's own keys (Settings, Couriers and texts). Without them, a test courier stands in on development machines only. Status arrives by signed webhook, and is also checked every minute.
- **A lost answer from Uber** is safe to retry: the same booking key is sent again, so a second courier is never booked.
- **Emails** go to every online customer when an order is sent, confirmed, ready to collect, on its way or cancelled, once per stage. They are sent after the page has loaded, so no queue worker is needed. `MAIL_*` must be set on the live server.
- **Texts** go out for confirmed, ready, on its way and cancelled, only if the brand connected its own Twilio account.

## Customer accounts and rewards (Phase 12)

- **Accounts are optional and belong to one brand.** They use their own login guard, so a customer can never reach a staff page, and the same email can have an account with two brands.
- **Password reset links** work once, for an hour, and are only sent by email. A new password logs out every other device.
- **Deleting an account** removes the login, addresses and points. Order records stay, without the link to the account, because the shop must keep its sales records.
- **Promo codes** are percentage or fixed, with a minimum order, last day, total uses, and "once per customer" or "first order only". Customers are recognised by account, email address or phone number. Orders that were rejected, cancelled or never paid do not count as a use.
- **Promo code and points can be combined.** At least £1 of food always stays to be paid. The delivery minimum looks at the basket before discounts. The till's own discounts are separate.
- **Points** are earned per whole £1 of food paid online (not delivery or tips), once the order is handed over and paid. Refunds take them back in proportion. Points spent on an order that does not go ahead are returned with a fresh expiry date. The rate that counts is the one shown when the customer ordered.
- **Reviews** can only be left on a completed online order, once, within 30 days. The brand chooses which appear. The storefront always states the total number and the average of all reviews, so the choice cannot mislead (Digital Markets, Competition and Consumers Act 2024).
- **Driver tips** appear on the shift report and the Reports page per driver, for deliveries by the shop's own drivers. They are never part of sales, VAT or the cash drawer. Tips on courier deliveries go to the courier company.
- **Tests run at midday UK time** (`tests/TestCase.php`), because sales "25 minutes ago" belong to the previous business day just after midnight.

### Most liked and Featured (Phase 18)

Agreed with the owner on 28 December 2026.

- Each shop has two lists, **Most liked** and **Featured**. Customers see them as the first sections and tabs of the menu, and on the brand's front page. The switch for the front page is under Settings, with the other sections.
- The Shop Admin (or Super Admin) manages them on the **Highlights** page: up to 8 dishes in each, in the order customers see. The front page shows as many as its template has room for (4 to 8).
- The owner chose free picking for "Most liked", without sales figures. Customers read that name as a fact and UK law does not allow misleading claims, so the page reminds staff to pick dishes customers really like.
- An empty list is not shown and never filled automatically. Dishes that are off sale or hidden online are left out.
- In its usual category a dish has a small label on its photo. A dish in both lists shows only "Most liked".
- The place in a list is `liked_rank` or `featured_rank` in `menu_items`. The old `is_featured` column is not used any more. It stays so that the previous release still runs after a rollback.

### Demo data and going live (Phase 13)

- `php artisan migrate --seed` builds a full demo: till sales, 20 online orders, reviews, a customer with points and a driver with tips. It refuses to run with `APP_ENV=production`, because the demo passwords are public.
- `php artisan usfms:owner` creates the platform owner on a live server, or gives them a new password.
- The steps for a live server are in [DEPLOYMENT.md](DEPLOYMENT.md).

## Front page and demo

Agreed with the owner on 27 December 2026.

- The product is called **Fryline** on the front page and in GOD Mode (`APP_NAME`). The name was not checked for trademarks or domains.
- The page at `/` is for restaurant owners and for people the owner demonstrates to: what the system does first, then the demo logins and a step-by-step guide. It has its own design, built around real pictures of the screens.
- Since 31 December 2026 the pictures of the till, kiosk, TV menu, customer app and staff app are of the real apps, not of the web pages, as the owner asked. The page only promises what has been tried: kiosk customers pay at the counter until the card readers are released, and only Android is named.
- Every demo login opens with one click, and its email, password and till PIN are shown. The GOD Mode login is not on the page and cannot be opened this way.
- No prices. Visitors ask on WhatsApp, through a shaking button at the bottom right with a message already written. The number is in `.env` (`WHATSAPP_NUMBER`), not in the code.
- The owner resets the demo by hand: "Reset demo" on the Tenants page, or `php artisan usfms:demo`. If a reset fails, the old demo stays as it was.
- The demo sells 58 dishes and 5 meals made from 65 ingredients bought from 7 suppliers, all listed in `database/seeders/DemoMenu.php`. `DemoMenuTest` checks that everything connects. There is no pork or alcohol.
- A reset replays a week of trading through the real services, in time order: buying, deliveries to the shops, till and online sales, a midweek delivery at new prices, wastage and a refund. It ends with today's sales so far. The open transfers and draft purchases ask for what actually ran low.
- The demo brand is marked `is_demo` in `tenants`. On any server it uses pretend card payments and couriers, sends no messages and refuses real keys. Real brands never get any of this.
- Visitors can change everything in the demo except the email, password, PIN, role and status of the shared logins (`App\Support\DemoLogins`). A till used by one visitor can be taken over by the next.
- One browser holds one staff login at a time. The page tells visitors to use a phone or a private window to watch two staff screens at once.

## The store link, for every app

Agreed with the owner on 28 December 2026. One app serves every brand, so it asks once where it belongs.

| Area | Decision |
|---|---|
| Entering it | The link is typed or pasted, or scanned as a QR code from the shop's Tills and settings page |
| What it names | The brand. A Shop Admin or Super Admin then signs in once, and that decides the shop: one shop is taken automatically, several are shown as a list. The same goes for a shop's only free till |
| Changing it | Not possible after the first successful sign-in, also not after signing out. Another brand needs a new installation. Before that, "Wrong store?" goes back to the link |
| Look | The brand's name and logo are on the sign-in, lock and main screens. The colours are the same for every brand |

- **The link is the only address an app knows.** It asks `/app.json` there for the API ([API.md](API.md)), so the same APK works for every server, a subfolder and a brand's own domain.
- **The API must be on the same website as the link**, and use HTTPS. Otherwise a wrong answer could send a manager's password to somebody else.
- **The QR code holds only the link**, no password or token, so a photo of it gives nobody access.
- **Removing an app deletes sales it has not sent.** The till says so wherever it shows how many are waiting.
- The code is drawn on our own server (`App\Support\QrCode`), with the `bacon/bacon-qr-code` package.

## Fryline POS, the till app (Phase 19)

Agreed with the owner on 28 December 2026. Four apps are planned (customers, kitchen, kiosk and till); the till comes first.

| Area | Decision |
|---|---|
| Devices | Android tablets and phones, always landscape: there is no upright layout. No iPad version |
| Built with | Expo with our own installable build, not the Expo Go app |
| Code | Its own folder and Git repository, `USFMS\POS`, next to this project |
| Printer | Not chosen. The app prints to 80mm ESC/POS printers on the shop's network, which covers most models. Printing is kept separate so other kinds can be added |
| Cash drawer | Opened by key. The app never opens it |
| Cards | Separate card machine; the app only records "card" |
| Offline | The same as the web till: paid sales, receipts, kitchen tickets and cashier PINs. Everything else needs a connection |
| Online orders | Popup and sound while the app is open, with accept and reject. No push messages |
| Sign-in | A Shop Admin or Super Admin signs in once, after the store link (see above). After that everyone uses a PIN |
| Web till | Both work for now. The web till will be switched off later, as separate work |
| Name | Fryline POS |
| Look | Copied from the owner's layout pictures of another till app: same layout and colours, with the brand's own name, pounds, and Eat In / Takeaway |
| Buttons left out | "Call In" (phone orders), "Custom Item" and "Price" from the pictures. They need changes on the server and in the reports, and may follow after version 1 |
| Distribution | An APK file installed directly. Play Store later |
| Version 1 | Everything the web till does, plus parking an order |
| Customer-facing total | Planned at first, then left out by the owner for now. Possible ways: turn the tablet round, a second screen, or a second device |

Phases: 1. API (done). 2. The app without screens: prices, storage, sending, printing (done). 3. Screens for tablets and phones, and the first build on Android (done). 4. Parking an order and a full test.

### The screens

- **One landscape layout.** A phone on its side gets the same screens with smaller buttons, because it has the width of a tablet but only half the height. Android 16 and newer ignore this on tablets unless the app asks for the old behaviour, which it does. That stops working once the app targets Android 17 (API 37), so keep the target at 36 or add an upright layout first.
- **Where the pictures and Fryline differ, Fryline's rules win.** "Reader: Discovering" became the till's connection, because there is no connected card reader. "Send" sends an Eat-In order to the kitchen unpaid, as "Pay later" does in the web till. "Call In" made room for "Orders".
- **"Would you like to pay now" is not asked before every payment.** A paid order goes to the kitchen by itself, so it would only be an extra tap. The same question is asked before sending without payment, and before recording a card payment.
- **The lock screen asked for the person and then the PIN** in version 1.0. From 1.1 the PIN is enough (Phase 31).
- **Only a manager can sign out the device.** Otherwise a cashier could stop the till, and only a manager can start it again.
- **A parked order is a basket, not a sale.** It stays on that device, also after a restart, and neither the kitchen nor the reports know about it. It may have a name. Picking one up parks the order on the screen, so nothing gets lost. Prices are the ones of the moment it is picked up, and dishes no longer on the menu are taken out with a message. Closing the shift says how many are left but does not stop.

### The API

- [API.md](API.md) describes every request. It starts with `/api/v1`, so a later version can exist beside it while old apps are still installed.
- **The app uses the web till's own code.** `Api\PosController` extends `PosController`, so a rule can never differ between the two.
- **A token belongs to a device, not to a person** (`devices` table). It decides the brand and the shop, so a request cannot name another one. Only the hash of the token is stored.
- **A device stops working when the manager who signed it in is deactivated or loses the shop**, as strict as a website login. Sales already taken stay on the device and are sent after another manager signs in.
- **Later apps** add their name to `Device::APPS` and their routes to `routes/api.php`. A token only opens the routes of its own app. Laravel Sanctum was not used, because its tokens know nothing about brands and shops.

## Many brands at once (Phase 22)

The goal is 30 brands with 4 shops each and about 200 orders a day per shop: 24,000 orders a day, 8.8 million a year.
Orders older than 2 years are to be archived; that is a separate project and not built yet.

- **Every search on a big table must stay inside one shop or brand and a short time.** An index does not help a search that means
  "everything this shop ever had, minus the finished ones". Check a new one with `EXPLAIN`: the rows read may grow with one day's
  orders, never with the shop's history.
- **Indexes and the screens they are for:**

| Table | Index | For |
|---|---|---|
| `orders` | `shop_id, status, completed_at` | Kitchen, orders in progress |
| `orders` | `shop_id, cancelled_at` | Cancelled orders on the kitchen app |
| `orders` | `shop_id, payment_status, placed_at` | Unpaid orders at the till, payment filter |
| `orders` | `tenant_id, business_date, shop_id` | Dashboards and reports |
| `orders` | `tenant_id, review_reason` | Sales to check |
| `online_orders` | `shop_id, state, due_at` | Order popup, online orders and drivers |
| `online_orders` | `shop_id, placed_at` | Today's earlier online orders |
| `online_orders` | `tenant_id, delivered_at` | Driver tips in reports |
| `online_orders` | `payment_state, updated_at` and `delivered_at, courier` | The every-minute check |
| `refunds` | `tenant_id, created_at` | Refunds in reports |

- **Reports name the shop as well as the order** when they read order lines and payments. With the order alone, the database reads
  everything the brand ever sold.
- **An online order nobody finished leaves the live screens 3 days after it was due.** It stays under Orders and in the reports.
- **Screens that are open all day look at a small file** (`ShopPulse`, `storage/app/public/pulse`), which changes when an order does.
  Only then do they ask for the orders, and once a minute in any case. The web server answers for that file without PHP. Its name
  cannot be guessed and it holds a random word, so it tells an outsider nothing. An update that skips model events must call
  `ShopPulse::changed()` itself.
- **Searching an order number still reads all orders of the shop**, because staff type any part of it. It is a rare action.

## Fryline Kitchen, the kitchen screen app (Phase 20)

Agreed with the owner on 28 December 2026. What was decided for all apps under Fryline POS also holds here.

| Area | Decision |
|---|---|
| Devices | Android tablets lying wide, and Android phones held upright, each with its own layout. No TV with a remote control |
| Screens | Every screen shows all orders of the shop. No stations for grill, fryer or drinks. A shop can use several screens |
| Steps | New, Preparing, Ready, Served, with one big button per order. After a tap, Undo shows for a few seconds. Orders can also be moved back later. No ticking off single dishes |
| Collection screen for customers | Not in version 1 |
| PIN | None. A manager signs the device in once. Signing it out needs a manager's email and password |
| Colours | As on the website: amber after half of the shop's preparation time, red once it has passed |
| Sound | Rings every few seconds while an order is under New. Mute lasts until the next new order |
| Cancelled orders | Stay in red with "do not make" and a different sound until someone taps OK, which clears them from every screen. Refunded dishes are crossed out |
| Offline | Orders stay on the screen under a red bar. Taps are kept on the device and sent later. If the order was moved elsewhere meanwhile, the newer state wins |
| Printing | Not in version 1 |
| Look | The theme of Fryline POS |
| Code | Its own folder and Git repository, `USFMS\Kitchen`, next to `POS` |
| Distribution | An APK file installed directly. Play Store later |
| Extras in version 1 | A list that adds up all dishes still to cook, and a switch between columns and one grid. No setting for the text size |

Phases: 1. API and the list of kitchen screens (done). 2. The app (done). 3. A full check on Android (done on an Amazon Fire tablet with a till order and a website order). 4. The store link, the same for every app (done).

Not tested yet: scanning the QR code with the camera by hand, a real phone (its layout was checked on the tablet), and a second make of tablet. Before the first shop gets the app it needs its own signing key.

### The server side

- **`KitchenService` holds the steps** for the website's kitchen screen and the app, so they cannot differ.
- **A kitchen screen is linked to a shop only.** It has no till, so a Shop Admin sees and disconnects it under Tills and settings, Kitchen screens.
- **`orders.cancel_seen_at`** remembers that someone in the kitchen pressed OK on a cancelled order. The website's kitchen screen does not use it: there, a cancelled order still disappears.
- **Online orders reach the kitchen only once the shop has accepted them.** Accepting stays with the till and the website.
- The app gets no prices, phone numbers or addresses.

### The app

- **The store link comes first**, as for every app (see above). A manager with one shop gets it at once, others pick from a list. The main screen shows the brand's logo and name with the shop's name; a phone held upright has room for the shop's name only.
- **Taps are stored first, shown at once and sent in order.** Each says which status the screen showed, so a repeated or late tap changes nothing.
- **A second tap within 0.6 seconds is ignored.** After a tap the next order slides under the finger, and a double tap would start that one too.
- **The layout follows the shape of the screen** instead of forcing one direction: wide screens show the three columns side by side, narrow ones show one at a time.
- **Mute covers every order that is on the screen at that moment.** Moving one of them back to New makes no noise; undoing a Start by mistake without Mute does.
- **Served orders** of the last hour (up to 8) are behind a button and can be moved back to Ready.
- **Meals count as the dishes in them** in the list of dishes to cook. Extras and removed ingredients are not split out there.
- **A disconnected screen hides the orders** at its next request, within a few seconds, and asks for a new sign-in, with the reason. A screen without a connection keeps showing its last orders until then.
- **"Ready" tells an online customer straight away**, by email or text, as on the website. Undo corrects the tracking page but cannot call the message back.

## The customer app (Phase 23)

Agreed with the owner on 28 December 2026. The owner's pictures of another restaurant's app decide the look: a home screen with banners and offers, a menu by category, a basket, checkout and orders. **The website decides how it works.** Where the two differ, the website wins.

| Area | Decision |
|---|---|
| Brands | One app per brand, with its own name, icon and colours. The first one is for the demo brand |
| Order of work | The API first, then the Android app |
| Check-in at the shop | Not for now. The kitchen starts once the shop accepts, as on the website |
| Pictures | Added in the admin: banners and offers under Settings, Website; a photo and a short text per category under Menu |
| Suggestions | In the basket only, called "You might also like", from Most liked and Featured. No offer to turn a dish into a meal |
| Notifications | Later. Version 1 updates the order while the app is open |
| Phones | Android first, as an APK file. iPhone later |
| Demo app | Called Burger Craft, with a burger icon in the brand's colours |
| Paying by card | The demo's test payment. Real cards and Google Pay through Stripe before the first real brand gets an app |

Also not in version 1: donations, a rewards arcade, a message centre and surveys.

### The server side

- **`StoreCheckout`, `CustomerAccounts` and `StoreContent` hold the rules** for the website and the app, so they cannot differ.
- **`customer_tokens` is separate from the staff devices.** One token is one phone of one customer. A new password ends them all.
- **"You might also like" and not "People also added"**: the second is a claim about other customers, which must be true by UK law.
- **A meal has no allergen list until its dishes are chosen.** An empty list would read as "free of allergens".
- **The server says how often the app asks about an order.** It can be changed for every phone without a new app.
- **Following an order uses its secret token**, as on the website, so guests can do it too. `ShopPulse` is not used, because it would show outsiders how busy a shop is.
- **Banners and offers are published together with the website's texts.** An offer disappears by itself after its last day, on the website too.
- **Without pictures the app still looks complete:** the front page picture is the banner, and a category shows its first dish that has a photo.
- **Every kind of limit counts on its own**, so checking prices never uses up someone's tries to sign in.
- **An existing demo brand gets its app pictures** when `DemoStorefrontSeeder` runs again. It adds pictures only where there are none.
- **A guest's order can be ordered again with its token**, also after signing in. An order of an account only by that person.

### The app

- **It is its own repository**, `USFMS\UserApp`. A brand is a folder with a name, colours and pictures, so another brand's app needs no other code. Its address stays out of Git.
- **An order is stored once, whatever happens.** It gets its `uuid` before it is sent and is kept on the phone. Without an answer the app says that it does not know, and orders nothing else until that is settled.
- **With a real card provider the app offers only paying at the shop or the door**, until Stripe's payment screen is built.
- **A code that turns out not to be for this person is taken off** at the checkout, with the reason and the new total.
- **Signing out clears the person's orders, details and addresses** from the phone.
- **Each brand's app needs its own signing key** before customers get it. It cannot be changed later without everyone installing the app again.

## Fryline TV Menu, the menu screens in the shop (Phase 24)

Agreed with the owner on 29 December 2026.

| Area | Decision |
|---|---|
| Purpose | A menu board: dishes, photos and prices. No order numbers |
| Look | Strong blocks of colour, meals and big prices, in the style of a well-known chicken chain. Only ideas from the layout, no logo or pictures of theirs. One design, in the brand's own logo and the two colours of its online shop |
| Devices | Android TV and Google TV, built in or as a box or stick |
| Number of TVs | Several for each shop, each with its own part of the menu (up to 12). A shop with one TV gives it everything |
| Direction | Lying wide or standing upright, chosen for each TV. The picture turns, not the TV's setting |
| Prices | One price; both, with "Eat In" and "Takeaway", where they differ |
| Control | "TV menus" on the website, for the Shop Admin and Super Admin, with a preview of each TV |
| Connecting | The TV shows a code and a QR code. Nobody types an address or a password with the remote control |
| Filling a TV | Pick categories, Most liked, Featured and posters, and put them in order. New dishes appear by themselves. Single dishes can be hidden from the TVs |
| Many dishes | Pages that change after 5 to 120 seconds, set for each TV |
| Promotions | Own pictures (posters). No videos |
| Times of day, such as breakfast | Not in version 1 |
| Sold out | Grey with "Sold out" instead of the price. A dish that is switched off disappears |
| Allergens | On every menu page: "Food allergy or intolerance? Please ask our staff before you order." |
| Calories | Not in version 1, see below |
| Test device | The owner's Fire HD 10 tablet. No TV yet |

**Calories: some brands must not use the screens yet.** In England, a business with 250 or more employees must show calories on its menu boards, also on electronic ones, and franchise shops can count together. Fryline stores no calories. Such a brand needs them added first. Source: the government's [guidance on calorie labelling](https://www.gov.uk/government/publications/calorie-labelling-in-the-out-of-home-sector/calorie-labelling-in-the-out-of-home-sector-implementation-guidance). The page "TV menus" says so too. This is our reading, not legal advice.

**Allergens:** the government's [best practice](https://www.gov.uk/government/publications/allergen-information-for-non-prepacked-foods-best-practice/allergen-information-for-non-prepacked-foods-best-practice) wants a clear message where the information is, when it is not on the menu itself. Staff see the allergens of a dish at the till.

### How it works

- **The website draws the screen, and the app only opens it.** `/tv` is a page with its own small script (`tv.js`, `tv.css`, `tv-sw.js`). So a new design reaches every TV without a new app, the preview on the website is exactly what the TV shows, and any browser can show it too. The app (`USFMS\TV`, its own Git repository) adds what a page cannot do: open by itself after a power cut, keep the screen on, and start the page again when it crashes, freezes or has never loaded.
- **The app knows the address of the platform, not of a brand.** All other apps ask for the store link; a TV does not, because nobody should type with a remote control. The address goes in when the app is built. Which shop it belongs to follows from the code.
- **A TV never holds a password.** It gets a token that is worth nothing until a manager enters the code. A code works once, for 15 minutes, and a manager has 10 tries in a minute.
- **A TV stays connected when the manager who connected it leaves**, unlike a till or kitchen screen. It shows only what every customer in the shop sees, and a dark menu would punish the shop. It stops when it is disconnected, when its shop is closed and when the brand is suspended.
- **Prices come from the till's own calculation** (`OrderPricer`), always with VAT. A dish with a choice that must be made shows its cheapest version, with "From" when the choice changes the price. Fees that are added by themselves, such as a service charge, are named at the bottom of every page.
- **"Sold out" needs "Block sales when ingredients run out"** in the shop's settings, because only then does the till refuse the dish. In other shops staff switch the dish off, and it disappears.
- **Changes arrive within about ten seconds.** Each shop has a second small file next to the one for orders (`ShopPulse::menuChanged`). It changes with every dish, price, poster and setting that a TV shows. The TV looks at it every ten seconds and asks for the menu only when it is different. **Code that changes the menu with a bulk `update()` must call `ShopPulse::menuChanged` or `brandChanged` itself**, as Highlights and Taxes do. Every five minutes the TV asks anyway; every minute where stock can sell out.
- **Without a connection** the TV keeps the last menu, also after it was switched off and on. A small red dot appears after a minute. Prices can be old then: the till is always right.
- **Against a burned-in picture:** pages change, each one shifts by a few pixels, and the coloured band changes sides every ten minutes. A TV that shows one single page all day has only the last two, so give it two pages or a poster.
- **Every night between 3 and 5** the page loads afresh, so that a small TV box stays quick.
- **The demo brand** gets three TVs in Camden. Resetting the demo disconnects any TV that was connected to it.

### Checked and not checked

Checked on 29 December 2026: the page at 1920 x 1080 and 1080 x 1920 in a browser, and the app on the Fire HD 10: connecting with a code, wide and upright, starting without a connection, opening by itself after the tablet restarted (about a minute after it was ready), and coming back after a crash and after a freeze of the page (about three minutes). In the browser a new price took 6 seconds, and disconnecting and a server that was away were tried too.

Not checked: a real Android TV with its remote control, an older TV box, how it reads from several metres away, a full day without stopping, the change of sides every ten minutes, and the app against a server with HTTPS, in a subfolder or on a brand's own domain.

**On a TV, also look at its own settings.** Many TVs switch themselves off after some hours without the remote control ("Auto power off", "Energy saver", "Inactivity"). That must be off, and no app can do it. Before the first shop gets the app it needs its own signing key.

## Fryline Kiosk, ordering by yourself in the shop (Phase 25)

Agreed with the owner on 29 December 2026.

| Area | Decision |
|---|---|
| Look | In the style of KFC's kiosk: big pictures, categories at the side, the basket at the bottom. Only ideas from the layout, no logo or pictures of theirs |
| Brands | One app per brand, with its own name, icon and colours, like the customer app. The first one is for the demo brand |
| Set-up | The app still asks for the store link once, then a Shop Admin or Super Admin signs in and picks the shop. An app of one brand refuses the link of another |
| Screen | Android, always upright: a standing screen of 21 to 32 inch, and tablets |
| Paying | By card at the kiosk or at the counter, from the start |
| Card company | **Not decided.** The card screens are built with a pretend payment, which only exists for the demo brand and in development. Other brands offer the counter only, until a company is chosen and connected |
| Kitchen | An order for the counter goes to the kitchen when it is paid at the till. One paid by card goes there at once |
| Not paid | Cancelled after 30 minutes. It never counts as a sale and takes no stock |
| Eat In or Takeaway | Asked first. No table number: food is collected by order number |
| Number and receipt | Large on the screen; printed too when the shop has an 80mm network printer |
| Allergens | On every dish and in the basket. Customers can mark theirs, and dishes that contain them get a clear warning; nothing is hidden. Always with "ask our staff" |
| Suggestions | "Make it a meal", "You might also like" once before paying, and Most liked and Featured as the first sections |
| Promo codes and points | Both. For points the customer scans the kiosk with their phone and signs in on the brand's website. Nobody types a password on the kiosk |
| No connection | The kiosk stops and sends people to the counter. It comes back by itself |
| Open | While a till shift is open in the shop. Staff can pause a kiosk |
| Card money | Counted apart as "Kiosk", in nobody's shift. Money paid at the counter belongs to the shift of that till |
| Idle screen | The brand's own banners and offers, with "Touch to order" |
| Someone walks away | After 1 minute "Are you still there?", and 20 seconds later the basket is cleared. Longer on the allergen page, never during a card payment |
| Accessibility buttons | Not for now (easy reach, larger text, high contrast and calling staff were offered). Normal text is large and clear |
| Language | English only |
| Staff | Hold a corner of the screen, then a manager's name and PIN. Signing out needs email and password |
| Added by us, agreed | A switch to hide a dish from the kiosk, for example alcohol, which needs an age check. Numbers K-0001 and up. Codes that are "once per customer" or "first order only" need the phone sign-in |

Phases: 25. Orders, payment, settings and reports on the server. 26. Promo codes, points and signing in by phone. 27. The app. 28. A full check on the tablet.

### How the kiosk works

- **The website decides everything about money.** The app sends dishes and the total it shows. The website works the price out again, and refuses the order when the totals differ.
- **An order for the counter waits at the till** as "waiting for payment" and is not in the kitchen, in the stock or in any report until a cashier takes the money. `kiosk:tend` runs every minute and cancels what nobody paid, so **the scheduler must run on the server**.
- **A lost connection never charges twice.** Every order has its own code. The app keeps it on the disk, asks again after a restart, and shows "Please ask our staff" until it has a clear answer.
- **Connecting a real card company** means one class like `SimulatedReader`, returned by `CardReaders`. It must pass the order's own code on to the company, so that a repeated request is never a second payment.
- **"You might also like":** with a burger or another main dish in the basket it shows only drinks, sides and desserts. Without one it shows Most liked and Featured.
- **The lock.** A new screen can be locked fully with one command from a PC before any account is added to it; the app's README has the steps. Without that, Android's own screen pinning is used: Android asks for a yes each time the app starts, and someone who knows the gesture can leave.

### Checked and not checked

Checked on 29 December 2026 on the Fire HD 10 against a test server on the PC: set-up, a wrong and a right sign-in, a whole order paid by pretend card and one paid at the till, up to the kitchen; a refused card; a connection lost during a payment, also with the app restarted; meals, extras, allergen warnings, promo codes, earning and using points; the receipt as text on a pretend printer; pausing, no open shift, nobody at the screen, no connection; screen pinning; signing out; and the shape of a 1080 x 1920 screen. The QR code was compared square by square with the right one.

The whole test suite passes: 279 tests here, and the tests of the app.

Not checked: a real card reader (no company is chosen), a real receipt printer, a real 21 to 32 inch screen, the full lock, scanning the store link or the kiosk's code with a real camera, a full day without stopping, and the app against a server with HTTPS or on a brand's own domain. Before the first shop gets the app it needs its own signing key.

## Stripe accounts per branch (Phase 29)

Agreed with the owner on 30 December 2026.

| Area | Decision |
|---|---|
| Accounts | A brand saves one or more Stripe accounts with a name. Each branch uses one of them; several branches can share one |
| Branch without an account | No card payment there. It never falls back to another account, so money cannot land in the wrong one |
| Choosing branches | While adding or editing an account: all branches, or only those that are ticked. "All" means the branches of today, so a new branch takes no cards until it is added. A branch that uses another account has to be removed there first. The list of branches below changes one directly |
| Who | Only the Super Admin sees and changes accounts. A Shop Admin sees whether the branch takes cards, not the account |
| Test and live | One set of keys per account at a time. Test keys are marked in Settings and at the checkout |
| Where customers pay | The website, and the customer app through Stripe's payment sheet (built in the app's own project) |

How it works:

- **An order remembers its account** (`online_orders.stripe_account_id`). Taking, releasing and refunding always use that one, also after the branch changed to another or the account was turned off.
- **Every account has its own webhook address**, `/{brand}/stripe/webhook/{account}`, and its own signing secret. One account can never confirm an order of another.
- **New keys are refused while an order is still being paid with the old ones** and the new keys cannot finish it. After a change from test to live keys, older card orders can only be refunded in Stripe itself.
- Changing the publishable key clears the old signing secret, because it belongs to another webhook.
- An account that a branch or an order uses can be turned off, not deleted.
- In development a brand without any account still pays with the simulated card. Once it has an account, a branch without one takes no cards, as on the live server.
- **The demo brand takes Stripe test keys, never live ones**, and everyone who logs in to it can change them (the owner's choice). Live keys are refused before Stripe is asked, and would not be used if they got in. Without any account the demo keeps its pretend card. Resetting the demo removes the accounts.

## The till by PIN, refunds and order lists (Phase 31)

Agreed with the owner on 30 December 2026. The app part is Fryline POS 1.1, in its own project. **The server must be live before a tablet gets 1.1.** POS 1.0 keeps working.

| Area | Decision |
|---|---|
| Unlocking a till | Type the PIN only. The system finds out who it is |
| Unique PINs | Two people of the same branch cannot have the same PIN. A Super Admin belongs to every branch |
| Refunds and cancelling | Cashiers may do both, without a manager. The person types their own PIN each time, and that name is recorded |
| What can be refunded | Dishes and quantities, as before. Delivery fee and tip only go back with a full refund. Money paid by card online goes back to that card |
| New online orders | Sound and a banner on every screen of the till app, no popup |
| Online Orders page | New ones with a countdown, in progress, and finished today. Staff follow an order to the end. No drivers or couriers on the till |
| Time to accept | "Time to accept an order" under Online ordering of each branch, for its Shop Admin and the Super Admin. After it the order is rejected by itself |
| Orders Overview | A table with filters and pages, for everyone with a PIN: all orders of the branch, from any day |
| Left out | Editing tips, reopening an order, and columns without data: receipt number, location, gift cards, subscriptions |
| Web till | Gets the PIN and refund rules, not the new pages |

How it works:

- **`users.pin_lookup` finds a person by PIN**: a code made from the PIN, the brand and the server's own key. It says nothing without `APP_KEY`. After a change of that key every PIN has to be set again.
- **PINs from before have no code yet.** The first time one is typed, everyone in the brand who has it gets the code. If two people at a shop turn out to share one, neither can use it alone until one is changed.
- **Wrong PINs are counted for the device**: five in a row stop it for a minute, and for 15 minutes from the third time in an hour. A browser that is not one of the shop's tills counts for its login, so making up a device does not help.
- **The refund's name is on the receipt, the X and Z report and the website's Orders page.**
- `online_orders.placed_with` says website or app. Orders from before do not know.

## Fryline Attendance, the staff app (Phase 32)

Agreed with the owner on 31 December 2026. The app is its own project; [TEAM-API.md](TEAM-API.md) describes its connection.

| Area | Decision |
|---|---|
| Who | One app for employees, Shop Admins and Super Admins. The login decides the branch and what the app shows. Every brand has it |
| New role | "Staff", for people who use no till and no kitchen screen. The Super Admin does not clock in |
| How | On one's own phone at the branch: tap an NFC sticker or scan the printed QR code. Both hold the same address |
| Location | Checked when clocking in and out, never in between. Outside or unknown: the time counts, but a manager has to check it |
| Two branches | The code says where somebody is. Hours are kept per branch |
| One phone each | The first phone is theirs. A manager allows another one. Two people on one phone on the same day have to be checked |
| No internet | No clocking in. The time always comes from the server |
| Breaks | Start and end button without scanning. Unpaid |
| Forgotten or wrong | The employee asks, the branch's admin decides. Admins can correct times themselves. Every change is kept with the old time, who and why |
| Never clocked out | Closed after 14 hours, and the admin enters the real time |
| Weekly plan | Admins plan shifts per person. Late, left early and absent come from it |
| Hours | Approved per week, download for Excel. No wages in the system |
| Leave | Requests for holiday, sick and other, without counting remaining days |
| Also in version 1 | Announcements for one or all branches, and tasks with a checklist: for people or the whole branch, once, daily or on weekdays, with a photo if the admin wants one. Photos are deleted after 90 days |
| Notices | Inside the app, plus reminders by the phone itself. No push messages |
| Shop Admin | Everything for their own branches. Only a Super Admin decides about a Shop Admin's own times |
| Website | Managers can do the same there, and print the QR code |
| Phones | Android only |
| Look and name | In the style of Connecteam, without its logo, name or pictures, in Fryline blue. "Fryline Attendance" until the brand's address is entered; then the brand's name and logo inside the app. The name under the icon cannot change after installing |

How it was built, where the owner left it open:

| Area | Choice |
|---|---|
| Where the rules are | `app/Services/Team`. The app (`Api/TeamController`, `Api/TeamManageController`) and the website (`livewire/shop/team`) both use them |
| Location | Only the distance to the branch is stored, not the position. At most 100 metres of the phone's own inaccuracy are allowed for. A branch without a position gives no flags, and its managers see a warning |
| Position of a branch | From the postcode until a manager sets it at the shop. 150 metres around it are fine; can be changed from 50 to 1000 |
| Late | More than 5 minutes after the start (0 to 60 per branch). Coming back after a pause in the same shift is neither late nor early |
| Without a plan | Clocking in without a planned shift is possible and shows as "Not planned" |
| Reminder | In the app 30 minutes after the planned end, or after 10 hours |
| Approved hours | Cannot be changed until a manager opens the week again |
| Second phone of a Shop Admin | They may sign in on it, but clocking in there is flagged |
| Demo | No binding to one phone and no flags for shared phones, because visitors share the logins |
| Task photos | Private: only people of that branch can open them. The server cannot make them smaller, so the app does, and more than 3 MB is refused |
| Scheduled | `team:tend` every five minutes, `team:tend --tidy` every night (photos after 90 days, notices after 60) |
