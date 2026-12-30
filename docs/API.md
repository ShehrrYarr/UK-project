# API for the apps

Version 1, for **Fryline POS**, **Fryline Kitchen**, **Fryline TV Menu** and the **customer app** of a brand. The customer app has its own sign-in and its own addresses, see [Customer app](#customer-app). **Fryline Attendance**, the staff app, is described in [TEAM-API.md](TEAM-API.md). A kiosk app will use the staff sign-in and add its own routes. All addresses start with `/api/v1` on the platform's address, for example `https://your-platform.co.uk/api/v1/login`. They also work on a brand's own domain.

- Send and accept JSON. Send `Accept: application/json`.
- After signing in, send `Authorization: Bearer <token>` and `X-App-Version: 1.0.0` with every request.
- **Money is whole pence** in requests, and in menus and receipts. Shift reports use pounds as text (`"106.00"`).
- The token decides the brand, the shop and `device_id`. If the app sends its own `device_id` with a sale, it is ignored.
- The live server must use HTTPS. A token is as good as a key to the till.

## The store link

An app is not built for one server. The first time it is opened it asks for the brand's address on the website, typed or scanned as a QR code. `GET <store link>/app.json` needs no sign-in and says which brand and which API belong to it:

```json
{ "brand": { "name": "Burger Craft UK", "slug": "burger-craft-uk", "logo": "https://your-platform.co.uk/storage/logo.png" },
  "api": "https://your-platform.co.uk/api/v1" }
```

- It works for `/slug` on the platform, for an install in a subfolder, and for a brand's own domain (`https://brand.co.uk/app.json`). `logo` is `null` when the brand has none.
- An unknown brand is `404`, a suspended one `403` with `reason: suspended`. The limit is 60 requests a minute per internet address.
- The app adds `https://` and removes `?`, `#` and the last `/`. When a deeper page such as `/burger-craft-uk/login` does not answer, it tries again without the last part.
- **The app refuses an `api` on another website than the link**, because passwords are sent there. `www.` makes no difference. Plain `http` is only for test builds.
- The brand's `slug` is what `POST /login` expects as `brand`. After the first successful sign-in the app keeps its store for good.
- The QR code is on the shop's Tills and settings page. It holds only the link, and it is made on our own server.

## Signing in

1. `POST /login` with `app` (`pos`), `brand` (the `slug` from the store link, such as `burger-craft-uk`), `email`, `password`, `device_id` (a UUID the app makes once and keeps) and `device_name`. Only a Shop Admin or Super Admin can do this. Answer: `token`, `brand`, `user`. The token is shown once; the server keeps only its hash.
2. `GET /pos/shops` lists the shops this person may use, each with its `tills`. `taken` means another device has the till.
3. `POST /pos/link` with `shop_id` and `till_id`. The device now belongs to that shop, and staff use their PIN.

A sign-in without a shop expires after an hour. After step 3 the token has no end date. It stops working when:

- the till is unlinked under Tills and settings, or in the demo another device takes the till over
- the same device signs in again, or `POST /logout` is called (this also frees the till)
- the person who signed it in is deactivated, loses the shop, or is no longer a Shop Admin or Super Admin
- the shop is deactivated or the brand suspended

## Knowing when something changed

`pulse` is the address of a small file whose text changes whenever an order of that shop does. It needs no token.

- Look at it every few seconds (kitchen 3, till 5 to 10) and ask for the orders only when the text is different, and once a minute anyway.
- Read the file **before** asking for the orders, and remember its text only when that request worked. Then no change is missed.
- If the file cannot be read but the server answers, ask for the orders every 10 seconds instead.

An app that keeps asking for the orders every 3 or 10 seconds still works, but costs the server far more.

## Till

| Request | Body | Answer |
|---|---|---|
| `GET /pos/bundle` | `?menu_hash=` of the menu the app has | Everything needed to sell offline: `menu`, `menu_hash`, `receipt`, `staff`, `till` with its open `shift` and `last_number`, `today`, `timezone`, `shop`, `brand`, `online_orders`, `reject_reasons`, `pulse`. `menu` is `null` when unchanged; `till` is `null` when it was deactivated |
| `POST /pos/pin` | `pin` | The person: `id`, `name`, `role`. `409 pin_shared` when two people have it. Five wrong tries in a row, refunds and cancelling included, stop this device's PINs for a minute, and for 15 from the third time in an hour. POS 1.0 also sends `user_id` |
| `POST /pos/shifts` | `till_id`, `cashier_id`, `opening_cash` | `id`, `opened` |
| `GET /pos/shifts/{id}` | | X report, or Z report once closed. `refunds` lists each one: `order_no`, `time`, `method`, `amount`, `reason`, `by` |
| `POST /pos/shifts/{id}/cash` | `cashier_id`, `type` (`in`, `out`), `amount`, `reason` | The report |
| `POST /pos/shifts/{id}/close` | `cashier_id`, `actual_cash`, `notes` | The Z report |
| `GET /pos/orders` | `?q=` part of an order number | Up to 50 receipts: today's and every unpaid one, or the search result from any day |
| `POST /pos/orders` | See below | The receipt. `201` when stored now, `200` when this `uuid` was already stored |
| `POST /pos/orders/{id}/pay` | `shift_id`, `cashier_id`, `payments` | The receipt |
| `GET /pos/orders/overview` | Filters, see below | All orders of the shop, in pages |
| `POST /pos/orders/{id}/refund` | `shift_id`, `pin`, `items` (`id`, `quantity`), `method`, `reason`, `prepared` | The receipt. The PIN says who refunds; `refunds[].by` has the name. With `manager_id` and `cashier_id` (POS 1.0) it is that manager's PIN |
| `POST /pos/orders/{id}/cancel` | `pin`, `reason`, `prepared` | The receipt, with `cancel_reason`. `manager_id` and `cashier_id` as above |
| `GET /pos/online-orders` | | Orders that need an answer, and automatic ones nobody has seen. Ask when `pulse` changed, see below |
| `GET /pos/online-orders/board` | | The page of online orders, see below |
| `POST /pos/online-orders/{id}/move` | `cashier_id`, `to` (`ready`, `collected`, `out`, `delivered`) | The order as in `active`. `409 not_possible` when another screen was faster |
| `POST /pos/online-orders/{id}/accept` | `cashier_id`, `minutes` (5 to 240) | `message`, `type` |
| `POST /pos/online-orders/{id}/reject` | `cashier_id`, `reason` | `message`, `type` |
| `POST /pos/online-orders/{id}/seen` | | Stops an automatically accepted order ringing on every screen |

### All orders

`GET /pos/orders/overview` takes these filters. All are optional, and an empty one means "any".

| Filter | Values |
|---|---|
| `page`, `per_page` | `per_page` is 10, 20 or 50. A page after the last one gives the last one |
| `sort` | `desc` (newest first) or `asc` |
| `q` | Part of an order number |
| `from`, `to` | `YYYY-MM-DD`, both days included |
| `payment` | `unpaid` (without cancelled orders), `paid`, `partially_refunded`, `refunded` |
| `source` | `till`, `website`, `app`, `kiosk` |
| `service` | `eat_in`, `takeaway`, `pickup`, `delivery` |
| `staff` | Who sold or accepted it |
| `method` | `cash`, `card`, `online`, `kiosk` |
| `status` | `waiting`, `new`, `preparing`, `ready`, `out`, `done`, `cancelled` |

The answer has `page`, `pages`, `total`, `unpaid` (all unpaid orders, whatever the filters) and `orders`: `id`, `order_no`, `date`, `time`, `source`, `service`, `status`, `staff`, `payment_status`, `methods`, `total`, `refunded`, `tip` and `receipt`. Online orders from before this existed have the source `online`, and neither the filter `website` nor `app` finds them. A delivery nobody marks as delivered is `out` for three days and then `done`.

### Online orders on the till

`GET /pos/online-orders/board` has everything that was answered. New orders are in `GET /pos/online-orders`, where `seconds_left` of `seconds_total` is for a countdown. An automatically accepted order is in both until someone has seen or moved it.

- `active` and `finished` (today's, at most 50): the fields of `GET /pos/online-orders` and `stage` (`accepted`, `preparing`, `ready`, `out`, `done`, `cancelled`, `rejected`, `expired`), `placed`, `late`, `reason`, `tip` (pence, not part of the receipt's total), `receipt` (`null` when it never became an order) and `steps`: the buttons to show. An order with a courier has none after `ready`, because the courier's messages do the rest.
- `auto_accept`, and `paused_until` as a time such as `18:30`, or `null`.

### A sale

```json
{
  "uuid": "0b8f...", "shift_id": 12, "cashier_id": 7, "order_no": "T1-0042", "order_type": "takeaway",
  "menu_hash": "64 characters", "offline": false, "placed_at": "2026-12-28T12:30:00Z", "total": 1100, "notes": null,
  "discount_id": null, "fee_ids": [],
  "items": [{ "item_id": 3, "quantity": 2, "modifiers": [11], "notes": null,
              "choices": [{ "slot_id": 1, "item_id": 5, "modifiers": [] }] }],
  "payments": [{ "method": "cash", "amount": 1100, "tendered": 2000 }]
}
```

- Save a paid sale on the device before sending it, and delete it only after a `200` or `201`. **Sending the same `uuid` again is always safe.**
- When there was no answer, send it again with `offline: true` and the original `placed_at`. It is then never refused because of a new menu, missing stock or a closed shift; differences are marked for the Shop Admin to review.
- `payments: []` is a pay-later order: Eat-In only, online only, and only if the shop allows it.
- `OrderPricer` calculates the price again. The app must use the same rules as `public/assets/js/usfms/pricing.js`.

## Kitchen (Fryline Kitchen)

Sign in with `app: kitchen` at `POST /login`, as above. A kitchen screen has no till, so steps 2 and 3 are:

2. `GET /kitchen/shops` lists the shops (`id`, `name`) this person may use.
3. `POST /kitchen/link` with `shop_id`. Several screens can work in one shop.

The token stops working for the same reasons as a till's, except that a Shop Admin disconnects the screen under Tills and settings, Kitchen screens.

| Request | Body | Answer |
|---|---|---|
| `GET /kitchen/orders` | | `now`, `timezone`, `brand`, `shop`, `prep_minutes`, `pulse` and `orders`. Ask when `pulse` changed, see below |
| `POST /kitchen/orders/{id}/move` | `from` (the status the screen showed), `by` (`1` or `-1`) | The order as it is now |
| `POST /kitchen/orders/{id}/seen` | | Takes a cancelled order off every screen |

- `orders` holds everything `pending`, `preparing` and `ready`, the last 8 `completed` ones of the past hour, and `cancelled` ones of the past 12 hours that nobody has confirmed with `seen`.
- An order moves only when its status is still `from`. Otherwise nothing changes and the answer shows the newer status, so **sending the same move again is safe**, and two screens move an order only one step.
- An order has `id`, `order_no`, `status`, `type` (`Eat-In`, `Takeaway`, `Pickup`, `Delivery`), `placed_at`, `completed_at`, `cancel_reason`, `unpaid`, `paper_ticket`, `notes`, `online` (`name`, `delivery`, `due_at`, or `null`) and `items`.
- An item has `id`, `name`, `quantity` as ordered, `refunded` (how many of those are cancelled), `modifiers` (`name`, `remove`), `notes`, `allergens` and `parts`, the dishes of a meal. The `quantity` of a part is for one meal.
- `now` is the server's clock. Use it for timers, because the clock of a tablet may be wrong.

## Customer app

The app with which people order food from one brand. All addresses start with `/api/v1/store/{brand}`, where `{brand}` is the `slug` from the store link. Staff tokens do not work here, and a customer's token does not work for the till or the kitchen.

- Everything below works for guests, unless it says **signed in**. Someone with an account also sends `Authorization: Bearer <token>`.
- Money is whole pence. Times are UTC. The home answer has the brand's `timezone`.
- The server holds all rules, the same ones as the website. **The app never calculates a price itself**, except to show one before the server answers.
- Pictures are full addresses, or `null` when there is none.

| Request | What it does |
|---|---|
| `GET /` | The home screen: `brand`, `colours`, `headline`, `announcement`, `banners`, `offers`, `about`, `social`, `points`, `links`, `shops` |
| `POST /shops-near` | Shops, nearest first. Send `postcode`, or `lat` and `lng` |
| `GET /shops/{shop}/menu` | The menu, ways to pay and opening hours of one shop |
| `POST /shops/{shop}/delivery` | `postcode` to `fee` and `min_order`, or an error when the shop does not deliver there |
| `POST /promo` | `code` to what it does |
| `POST /shops/{shop}/price` | The price of a basket |
| `POST /shops/{shop}/orders` | Sends an order |
| `GET /orders/{token}` | One order. The token is the key to it, so also for guests |
| `GET /orders/{token}/status` | Only `key` and `check_seconds` |
| `POST /orders/{token}/review` | `rating` 1 to 5 and `comment`, when the order says `can_review` |
| `POST /orders/{token}/test-payment` | Approves the payment, only while the brand has the test provider |
| `GET /orders` | **Signed in.** The last 20 orders |
| `POST /orders/{token}/again` | An old order as a new basket. `missing` counts the dishes that are gone. An order of an account needs that person's sign-in |

### Home

- `colours` has `brand` and `accent`, with `on_brand` and `on_accent` for text on them.
- `banners` always has at least one. The app writes `title` over the picture; it can be empty.
- `offers` have `title`, `text`, `code`, `last_day` (`YYYY-MM-DD` or `null`) and `image`. Ended offers are left out.
- `points` is `null` when the brand has no scheme. Otherwise `step` points are worth `pence`, and `per_pound` points are earned per pound.
- Each shop has `collection` and `delivery` with `on` (the shop offers it), `open` (now), `hours`, `minutes` and a `text` such as "Open now". **Show a service that is not available, with that text.**
- Customers read "Pickup". `collection` is only its name in the API.

### Menu

- Send the `menu_hash` you have as `?hash=`. When nothing changed, `menu` is `null` and the answer is small.
- `categories` have a text, a picture and the ids of their `items`. `highlights` are the lists Most liked and Featured. `suggestions` are dishes for "You might also like" in the basket.
- An item with `only_in_meals` is not sold on its own. It is in the list because a meal offers it.
- `groups` hold the extras: `min` and `max` (`null` is no limit) say how many to choose. `slots` are the choices of a meal, with an `upcharge` per option.
- **`allergens` is `null` for a meal, because it depends on the dishes chosen in it.** Never show that as "none". The price answer has the allergens of every line, choices included.
- `checkout` has `gateway` (`simulated`, `stripe`, or `null` when this shop takes no cards online), `public_key`, `test_mode` (say that no real money is taken), `in_person` (whether people can pay at the shop or the door) and `promo_codes` (whether to show that field).

### Price and order

Both take `items`, each with `item_id`, `quantity`, `modifiers` (ids), `choices` (`slot_id`, `item_id`, `modifiers`) and `notes`.

`price` also takes `service`, `postcode`, `promo` and `points`. It answers with `lines`, `subtotal`, `discount`, `discount_name`, `fees`, `total`, `vat`, `delivery`, `promo` and `points` (`usable`: the most this basket can use, `earns`).

`orders` also takes:

| Field | |
|---|---|
| `uuid` | Made once per order. Sending the same order again stores it once and gives the same `token` |
| `service` | `collection` or `delivery`. The customer chooses, nothing is chosen beforehand |
| `payment` | `card` or `in_person` |
| `total` | The `total` the customer saw, without the tip. When it is not right any more, the order is refused with `menu_changed` |
| `tip` | For the driver, only with delivery |
| `name`, `phone`, `email`, `notes` | |
| `address_line1`, `address_line2`, `town`, `postcode`, `delivery_notes` | Only for delivery |
| `promo`, `points` | Points need a signed-in customer |
| `replaces` | The `token` of a card order that was not paid, when the customer went back and changed something. Its promo code and points are given back first |

The answer has `token`, `stage` and `pay`. `pay` is `null` when there is nothing to pay now. Otherwise it has `gateway`, `public_key`, `amount` and the `secret` for Stripe's own payment sheet. **Always use the `public_key` of this answer:** shops of one brand can have different Stripe accounts, and an order stays with the one it was made with. The payment sheet also handles Google Pay. With `gateway: simulated`, call `test-payment`. Card details never reach our server.

### Following an order

Ask `status` every `check_seconds`. Load the whole order only when `key` changed. Stop when `check_seconds` is `null`. `stage` is one of `awaiting_payment`, `placed`, `accepted`, `preparing`, `ready`, `out`, `done` and `cancelled`; an order that ran out of time or was refused is `cancelled`. `headline` and `detail` are ready to show, and `steps` say how far it is. `order_no` is `null` until the shop has accepted.

### Account

| Request | |
|---|---|
| `POST /account/register` | `name`, `phone`, `email`, `password` (at least 8 characters), `device_name` |
| `POST /account/login` | `email`, `password`, `device_name` |
| `POST /account/forgot` | `email`. The answer is the same whether or not there is an account. The link in the email opens the website |
| `GET /account` | **Signed in**, as are all below: `customer`, `points` and saved `addresses` |
| `POST /account/details` | `name`, `phone`, `email`. A new email address needs `current_password` |
| `POST /account/password` | `current_password`, `password`. Signs out everywhere else and **answers with a new `token`** |
| `DELETE /account/addresses/{id}` | |
| `POST /account/logout` | This phone only |
| `POST /account/delete` | `current_password`. Orders stay with the shop without the account |

A token belongs to one customer of one brand and ends after 180 days without use. The server keeps only its hash.

### Errors of the customer app

They look like the errors below. `reason` can be:

| Reason | Status | What the app does |
|---|---|---|
| `signed_out` | 401 | Forget the token and ask to sign in again |
| `unknown_brand`, `store_closed`, `suspended` | 404, 404, 403 | Say that the store is not open |
| `unknown_shop`, `unknown_order` | 404 | Choose another shop, or remove the order from the list |
| `menu_changed` | 409 | Load the menu and the price again and show what changed |
| `closed` | 409 | The shop does not take these orders now |
| `already_sent` | 409 | Make a new `uuid` |
| `delivery`, `below_minimum`, `promo`, `payment_method`, `out_of_stock` | 422 | Show the message at that part of the checkout |
| `payment_failed` | 502 | Try again, or pay another way |

Limits per minute for one internet address: sign in 20, sign up 20, forgotten password 5, promo codes 15, postcodes 40, orders 30, prices 120. Five wrong passwords for one email address also block it for a minute.

## TVs (Fryline TV Menu)

A TV does not sign in and does not ask for a store link. It asks the platform for a code, and a manager enters that on the page "TV menus". The page `/tv` does all of this itself, so an app only has to show that page.

| Request | Body | Answer |
|---|---|---|
| `POST /tv/pair` | `name` of the device, may be left out | `201` with `code` (6 letters and digits), `token`, `minutes` (15) and `qr`, an SVG picture that leads a manager to the right page. No token needed. At most 30 a minute per internet address |
| `GET /tv/menu?hash=` | | `hash`, `menu`, `pulse`, `check` and `page` |

1. Show the code and ask for `GET /tv/menu` with the token every 4 seconds. `401` means that nobody has entered the code yet. After `minutes`, ask for a new one.
2. From then on the token works until the TV is disconnected or deleted (`401`, show a new code), or the shop is closed or the brand suspended (`403`, take the menu off the screen and keep trying; it comes back by itself).
3. Look at `pulse` every 10 seconds, as described above. This file changes with the menu and not with orders. Ask for the menu when it is different, and every `check` seconds anyway (300, or 60 in shops where stock can sell out).
4. Send the last `hash`. While nothing has changed, `menu` is `null`.
5. When `page` is not the version of the page that is open, load the page again, once.

- `menu` has `brand` (`name`, `logo`), `shop`, `screen`, `turn` (0, 90 or 270 degrees clockwise), `seconds` per page, `colours`, `allergy` (a text that must be on every page), `fees` (texts) and `slides`, in order.
- A slide is a list of dishes (`id`, `type`, `title`, `items`) or a poster (`id`, `type: poster`, `title`, `image`, `seconds`).
- A dish has `name`, `description`, `image`, `eat_in` and `takeaway` in pence with VAT, `from` (the price depends on a choice) and `sold_out`, in which case both prices are `null`.
- A TV can call nothing else, and `POST /login` does not know the app `tv`.

## Kiosk (Fryline Kiosk)

Signs in like the till: store link, `POST /login` with `app: kiosk`, `GET /kiosk/shops` and `POST /kiosk/link`. Only a Shop Admin or Super Admin can.

| Request | Body | Answer |
|---|---|---|
| `GET /kiosk/bundle?hash=` | | Everything the kiosk shows, see below |
| `POST /kiosk/price` | `order_type` (`eat_in` or `takeaway`), `items` as at the customer app, `promo`, `points` | `lines` with their `allergens`, `subtotal`, `discount`, `fees`, `total`, `vat` in pence |
| `POST /kiosk/orders` | the same, with `customer` once signed in, `uuid`, `payment` (`card` or `counter`) and the `total` on the screen | `201` and the order |
| `GET /kiosk/orders/{uuid}` | | The order. Ask every 2 seconds while a card payment runs |
| `POST /kiosk/orders/{uuid}/cancel` | | The order. Stops a card payment. If the card was faster, `state` is `done` |
| `POST /kiosk/orders/{uuid}/test-payment` | `approve` | Plays the customer's card. Only where `pay.card` is `simulated` |
| `POST /kiosk/customer` | | `201` with `token`, `number` (3 digits), `address` and `qr`, an SVG picture of the address |
| `POST /kiosk/customer/state` | `customer`: that token | `state` (`waiting`, `opened`, `signed_in` or `ended`), and once signed in the first `name` and `points` |
| `POST /kiosk/customer/end` | `customer` | Signs the customer out at the kiosk |
| `POST /kiosk/staff` | `user_id`, `pin` | `id`, `name`, `paused`. A manager's PIN opens the staff menu |
| `POST /kiosk/pause` | `user_id`, `pin`, `paused` | `paused` |

- The bundle has `closed` (`null`, `paused` or `no_shift`), `brand`, `shop`, `colours`, `banners`, `offers`, `allergens` (the names of all 14) and `allergy` (a text to show with them), `pay` (`card` is `null` when no card company is connected; `minutes` is how long an unpaid order waits), `promo_codes`, `points` (the rules, or `null`), `sign_in`, `managers` for the PIN, `pulse`, `check`, `menu_hash` and `menu`.
- Look at `pulse` every 10 seconds and load the bundle when it is different, and every `check` seconds anyway. Send the last `menu_hash` as `hash`: while the menu is the same, `menu` is `null`.
- Every dish has `eat_in` and `takeaway` in pence with VAT. `allergens` is `null` when the list is not complete; never show that as "none". A dish with `only_in_meals` is not sold alone.
- An order has `uuid`, `state`, `declined`, `total`, `order_no` and `receipt`. `state` is `paying` (at the card reader), `waiting` (to be paid at the counter), `done` or `closed` (refused, stopped or not paid in time).
- **Points and codes for new customers** need the customer's own phone, only when `sign_in` is `true`. Show `qr` and `number`, and ask for the `state` every 2 seconds. The code can be scanned for 3 minutes. From `opened` on the customer is logging in on their phone and has 10 minutes. The phone shows the same number and asks whether to go on. After `signed_in`, send the token as `customer` with every price and order; it works for 30 minutes and only at this kiosk. Always call `customer/end` when the customer is done. `409 customer_gone` means that the visit is over: forget the token and go on without it.
- `price` then has `points` with `balance`, `usable` (the most for this order), `step`, `pence` per step and `earns`.
- Repeating `POST /kiosk/orders` with the same `uuid` and the same content returns the same order. After `closed`, start again with a new `uuid`.
- An order for the counter appears at the till with the status `waiting`. `POST /pos/orders/{id}/pay` makes it a sale and sends it to the kitchen.

## Errors

Refusals have a `message` to show to staff and usually a `reason` to act on. Wrong input is `422` with `errors` per field.

| Status | `reason` | What the app does |
|---|---|---|
| 401 | `signed_out` | Keep unsent sales, ask a manager to sign in again |
| 403 | `no_access`, `suspended`, `wrong_app` | The same |
| 409 | `not_set_up`, `already_linked` | Finish or restart the set-up |
| 409 | `till_taken` | Load the bundle again |
| 409 | `menu_changed` | Load the bundle and show the new total |
| 409 | `closed`, `already_sent` | Kiosk: send the customer to the counter, or start a new order |
| 409 | `shift_closed`, `shift_open` | Load the bundle again |
| 409 | `pin_shared` | Two people at this shop have this PIN. Head office sets a new one |
| 409 | `not_possible` | Load the board again |
| 422 | `out_of_stock`, `payment_mismatch`, `payment_required`, `unavailable`, `pin_wrong`, `rejected` | Show the message |
| 429 | `pin_locked`, or none | Wait. A device may send 300 requests a minute |
| 5xx, or no answer | | Treat as offline |
