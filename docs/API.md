# API for the apps

Version 1, for **Fryline POS**, **Fryline Kitchen** and **Fryline TV Menu**. The kiosk and customer apps will use the same sign-in and add their own routes. All addresses start with `/api/v1` on the platform's address, for example `https://your-platform.co.uk/api/v1/login`. They also work on a brand's own domain.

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
| `POST /pos/pin` | `user_id`, `pin` | The person. Five wrong tries lock that person for five minutes |
| `POST /pos/shifts` | `till_id`, `cashier_id`, `opening_cash` | `id`, `opened` |
| `GET /pos/shifts/{id}` | | X report, or Z report once closed |
| `POST /pos/shifts/{id}/cash` | `cashier_id`, `type` (`in`, `out`), `amount`, `reason` | The report |
| `POST /pos/shifts/{id}/close` | `cashier_id`, `actual_cash`, `notes` | The Z report |
| `GET /pos/orders` | `?q=` part of an order number | Up to 50 receipts: today's and every unpaid one, or the search result from any day |
| `POST /pos/orders` | See below | The receipt. `201` when stored now, `200` when this `uuid` was already stored |
| `POST /pos/orders/{id}/pay` | `shift_id`, `cashier_id`, `payments` | The receipt |
| `POST /pos/orders/{id}/refund` | `shift_id`, `cashier_id`, `manager_id`, `pin`, `items` (`id`, `quantity`), `method`, `reason`, `prepared` | The receipt |
| `POST /pos/orders/{id}/cancel` | `cashier_id`, `manager_id`, `pin`, `reason`, `prepared` | The receipt |
| `GET /pos/online-orders` | | Orders that need an answer, and automatic ones nobody has seen. Ask when `pulse` changed, see below |
| `POST /pos/online-orders/{id}/accept` | `cashier_id`, `minutes` (5 to 240) | `message`, `type` |
| `POST /pos/online-orders/{id}/reject` | `cashier_id`, `reason` | `message`, `type` |
| `POST /pos/online-orders/{id}/seen` | | Stops an automatically accepted order ringing on every screen |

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

## Errors

Refusals have a `message` to show to staff and usually a `reason` to act on. Wrong input is `422` with `errors` per field.

| Status | `reason` | What the app does |
|---|---|---|
| 401 | `signed_out` | Keep unsent sales, ask a manager to sign in again |
| 403 | `no_access`, `suspended`, `wrong_app` | The same |
| 409 | `not_set_up`, `already_linked` | Finish or restart the set-up |
| 409 | `till_taken` | Load the bundle again |
| 409 | `menu_changed` | Load the bundle and show the new total |
| 409 | `shift_closed`, `shift_open` | Load the bundle again |
| 422 | `out_of_stock`, `payment_mismatch`, `payment_required`, `unavailable`, `pin_wrong`, `rejected` | Show the message |
| 429 | `pin_locked`, or none | Wait. A device may send 300 requests a minute |
| 5xx, or no answer | | Treat as offline |
