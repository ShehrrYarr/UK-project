# API for Fryline Attendance

The staff app: attendance, the weekly plan, leave, tasks and announcements. One app for employees, Shop Admins and Super Admins. The general rules, the store link and the errors are in [API.md](API.md). All addresses here start with `/api/v1/team`.

## Rules for all requests

- Send `Accept: application/json`, `Authorization: Bearer <token>` and `X-App-Version`.
- An error has `message` (show it) and `reason` (react to it). Wrong input is `422` with `errors` per field and no `reason`.
- **Times in answers** are ISO 8601 with the brand's own offset: `2026-12-31T09:02:11+00:00`. Show the hours as they are written, never in the phone's time zone. **Times in requests** are local, without an offset: `2026-12-31T09:00`. **Dates** are `2026-12-31`. A week starts on Monday; `week` may be any date in it.
- **Durations are whole minutes.**
- The server's clock decides when somebody clocked in. The phone's time is never used for that.
- `manager` in `GET home` says which half of the app to show. The server checks every request itself.

## Signing in

`POST /api/v1/login` with `app: "team"`, `brand`, `email`, `password`, `device_id` and `device_name`. Everybody may sign in: `super_admin`, `shop_admin`, `cashier`, `kitchen`, `driver` and `staff`. The answer is `201` with `token`, `brand` (`name`, `slug`, `logo`), `user` (`id`, `name`, `email`, `role`, `role_label`) and `manager`. There is no shop to choose: the login decides the branches.

**One phone per employee.** The first phone somebody signs in on becomes theirs. On another one the password is checked, and the answer is `409` with `reason: other_phone`. The new phone is then waiting for a manager; signing in again works as soon as it is allowed, and the old phone is signed out. Shop Admins and Super Admins can sign in on several phones, but a Shop Admin who clocks in on a phone that is not theirs gets the flag `other_phone`. In the demo brand any phone can be used.

`device_id` must stay the same when the app is installed again, or a manager has to allow the "new" phone. Make it from Android's own id for the app (a UUID from its hash), not at random.

`POST /api/v1/logout` signs out. The phone stays theirs. A token ends when the person is switched off, gets a new password, or when a manager removes the phone.

`POST password` with `current` and `new` (at least 8 characters) changes the own password. This phone stays signed in.

## What a person sees first

**`GET home`**

```json
{ "now": "2026-12-31T09:20:00+00:00", "timezone": "Europe/London",
  "user": { "id": 7, "name": "Priya Patel", "email": "...", "role": "cashier", "role_label": "Cashier" },
  "brand": { "name": "Burger Craft UK", "slug": "burger-craft-uk", "logo": null },
  "manager": false, "clocks_in": true,
  "shops": [ { "id": 5, "name": "London Camden Branch", "address": "45 High Street, London, NW1 8AB" } ],
  "current": { "...": "an attendance, or null when not at work" },
  "today": { "minutes": 20, "break_minutes": 0, "shifts": [ "planned shifts of today" ] },
  "week": { "minutes": 1220, "planned_minutes": 2400 },
  "next_shift": { "...": "the next planned shift after today, or null" },
  "counts": { "notices": 2, "announcements": 1, "tasks": 3, "to_check": 0, "requests": 0 },
  "announcements": [ "the three newest" ], "tasks": [ "today's open ones, at most five" ] }
```

`clocks_in` is `false` for a Super Admin. `to_check` and `requests` are for managers, `0` for everybody else. Ask again when the app comes to the front, and at most once a minute while it is open.

## Clocking in and out

The QR code and the NFC sticker of a branch hold the same address: `https://<platform>/<brand>/clock/<code>`, with a `code` of 32 letters and digits. On a brand's own domain it is `https://<domain>/clock/<code>`. The app only needs the last part, but it should check that the address belongs to its own store and otherwise say that this is not a code of this brand. For NFC the app writes this address as a URI record, plus an Android application record so that a tap opens the app.

**`POST clock`**

| Field | |
|---|---|
| `action` | `in` or `out`. The app says what it wants, so a second scan by accident changes nothing |
| `method` | `qr` or `nfc` |
| `code` | from the QR code or sticker |
| `request_id` | a UUID, new for each press of the button and the same when the app tries again after losing the connection |
| `latitude`, `longitude`, `accuracy` | metres for `accuracy`. All three `null` when the location is switched off, refused or not found within a few seconds |
| `mocked` | `true` when Android says that the location is a fake one |

Answers with the attendance (`201` for `in`, `200` for `out`). The same `request_id` again gives the same attendance.

| Status | `reason` | |
|---|---|---|
| 404 | `unknown_code` | Not a code of this brand, or an old one |
| 403 | `other_branch` | The person does not work at that branch |
| 403 | `not_for_you` | Super Admins do not clock in |
| 409 | `already_in` | with `current` |
| 409 | `not_in` | Clocking out without having clocked in |
| 409 | `wrong_branch` | Clocking out at another branch than the one where they clocked in |

There is no clocking in without a connection. The app says so and saves nothing.

**Nobody is stopped by a bad location.** The time counts, gets a flag and waits for a manager. An attendance:

```json
{ "id": 91, "user": { "id": 7, "name": "Priya Patel" }, "shop": { "id": 5, "name": "London Camden Branch" },
  "date": "2026-12-31", "clock_in": "2026-12-31T09:02:11+00:00", "clock_out": null,
  "in_method": "nfc", "out_method": null, "in_distance": 12, "out_distance": null,
  "breaks": [ { "id": 3, "start": "...", "end": null } ], "on_break": true,
  "worked_minutes": 18, "break_minutes": 5,
  "shift": { "id": 40, "start": "...", "end": "..." }, "late_minutes": 0, "left_early_minutes": 0,
  "state": "working", "needs_check": false, "flags": [ ], "labels": [ ], "note": null, "reject_reason": null, "changed": false, "can_decide": false }
```

- `state`: `working`, `on_break`, `to_check`, `recorded`, `approved` or `rejected`. Rejected hours count as nothing.
- `flags`: `outside`, `no_location`, `fake_location`, `shared_phone` (another person clocked in with this phone that day), `other_phone`, `auto_closed` (never clocked out). `labels` has one short sentence for each. Someone at work can have flags too, then `needs_check` is `true` while `state` is still `working`; `to_check` comes after they leave, unless a manager checked it before. `flags` stay on the record after it was checked, so show them as open only when `needs_check` is `true`.
- `in_distance` and `out_distance` are metres from the branch, `null` when unknown. A branch without any position gives no flags; managers see `latitude: null` in `manage/site`.
- `worked_minutes` is without breaks and goes on while somebody works. Count the seconds on the phone from `clock_in`, the breaks and `now`.
- `method` can also be `manual` (entered by a manager) or `auto`.
- After 14 hours the server clocks a person out, with the flag `auto_closed`.

**`POST break`** with `action` (`start`, `end`) and `request_id` answers with the attendance. No scan and no location. Breaks are unpaid. `409` with `not_in`, `already_on_break` or `not_on_break`. Clocking out ends a break.

## My hours, shifts and requests

| Request | |
|---|---|
| `GET attendance?from=&to=` | `days`: newest first, each with `date`, `worked_minutes`, `break_minutes` and `entries`; and `total` with `worked_minutes`, `planned_minutes`, `approved_minutes`. At most 62 days |
| `GET shifts?from=&to=` | Published shifts: `id`, `shop`, `date`, `start`, `end`, `minutes`, `note`, `status` (`coming`, `working`, `late`, `done`, `absent`, `leave`) |
| `GET corrections` | Own requests, newest first |
| `POST corrections` | `attendance_id` (or `shop_id` when the whole day is missing), `clock_in`, `clock_out`, `break_minutes`, `reason` |
| `DELETE corrections/{id}` | Takes back a request nobody decided yet |
| `GET leave` | Own requests |
| `POST leave` | `type` (`holiday`, `sick`, `other`), `from`, `to` (both days included), `note` |
| `DELETE leave/{id}` | Takes back a request nobody decided yet |

A correction: `id`, `user`, `shop`, `attendance_id`, `before` (`clock_in`, `clock_out`, `break_minutes`, or `null`), `clock_in`, `clock_out`, `break_minutes`, `reason`, `state` (`waiting`, `approved`, `rejected`), `answer`, `decided_by`, `created_at`, `can_decide`. Leave: `id`, `user`, `type`, `type_label`, `from`, `to`, `days`, `note`, `state`, `answer`, `decided_by`, `created_at`, `can_decide`.

Refusals are `409` with `already_waiting`, `overlaps`, `approved` (those hours are closed), `already_in` (still at work, so clock out first) or `decided`. Impossible times are `422` with `in_future`, `wrong_times`, `too_long` (24 hours) or `wrong_break`. All have a `message` to show. The same goes for the managers' requests below.

## Announcements, tasks and notices

| Request | |
|---|---|
| `GET announcements?page=` | `announcements` and `pages`. Each: `id`, `title`, `body` (plain text), `shop` (`null` for all branches), `author`, `created_at`, `read` |
| `POST announcements/{id}/read` | |
| `GET tasks?date=` | Tasks for that day (today, or up to 7 days back) |
| `POST tasks/{id}/check` | `date`, `checked`: the ids of all ticked lines. Saves a checklist that is not finished |
| `POST tasks/{id}/done` | `multipart/form-data`: `date`, `checked[]`, `note`, `photo` (JPEG or PNG, at most 3 MB). **The server cannot make pictures smaller**, so the app must: at most 1600 px and JPEG, usually 200 to 400 KB, without the location that cameras write into pictures |
| `POST tasks/{id}/undo` | `date`. Only one's own, on the same day |
| `GET notices` | The 50 newest: `id`, `type`, `title`, `body`, `target`, `created_at`, `read` |
| `POST notices/read` | `ids`, or nothing for all |

A task: `id`, `title`, `details`, `shop`, `for` (`branch` or `people`), `date`, `due` (time or `null`), `overdue`, `needs_photo`, `lines` (`id`, `text`, `checked`), `done`, `done_by`, `done_at`, `note`, `photo` (an address that needs the token, or `null`). A branch task is done once for everybody; a task for people is done by each of them. Refusals: `409 already_done`, `422 lines_open`, `422 photo_needed`, `409 too_late`. A task can be ticked off until the end of the day after it, for night shifts. A new photo has to be sent again after `undo`.

`target` says where a notice leads: `{ "screen": "attendance" | "shifts" | "corrections" | "leave" | "announcement" | "task" | "check" | "requests", "id": 12, "date": "2026-12-31" }`. New notices are seen when the app is opened; there are no push messages. The phone itself should remind people of a planned shift and of clocking out.

## For managers

Every address below starts with `manage/`. A Shop Admin works with their own branches, a Super Admin with all of them. `shop_id` is needed unless it says otherwise. Another branch is `403 no_access`.

**Only a Super Admin decides about a Shop Admin's own times, corrections, leave and phone** (`403 needs_super_admin`). `can_decide` says so beforehand.

| Request | |
|---|---|
| `GET manage/today` | `shop_id` or nothing for all one may see. `shops`: each with `working`, `on_break`, `late`, `absent`, `coming`, `to_check`, `requests`. With `shop_id` also `people`: `user`, `status` (`working`, `on_break`, `late`, `absent`, `coming`, `finished`, `leave`), `attendance`, `shift` |
| `GET manage/people` | `shop_id`. `id`, `name`, `role`, `role_label`, `phone` (`name`, `since`, or `null`), `waiting_phone` |
| `GET manage/attendance` | `shop_id`, `from`, `to`, `user_id`, `only` (`to_check`; without dates it finds those of all weeks). A list of attendances, oldest first. At most 62 days |
| `POST manage/attendance` | A forgotten day: `shop_id`, `user_id`, `clock_in`, `clock_out`, `break_minutes`, `reason` |
| `POST manage/attendance/{id}` | Corrects one: `clock_in`, `clock_out` (may be left out while they are still at work), `break_minutes`, `reason`. Settles its flags |
| `POST manage/attendance/{id}/check` | `accept` (true or false), `reason` (needed for false). One that is `auto_closed` must be corrected instead: `422 time_needed` |
| `GET manage/attendance/{id}/changes` | `action`, `label`, `by` (`null`: the system), `at`, `before`, `after` (`clock_in`, `clock_out`, `break_minutes`), `reason` |
| `GET manage/timesheet` | `shop_id`, `week`. `days`, `people`: `user`, `days` (`date`, `worked_minutes`, `leave`), `worked_minutes`, `planned_minutes`, `break_minutes`, `late`, `absent`, `to_check`, `state` (`open`, `to_check`, `approved`), `can_decide`; and `total` |
| `POST manage/timesheet/approve` | `shop_id`, `week`, `user_ids` (or nothing for everybody). Leaves out people with something to check or still at work, and names them in `skipped` |
| `POST manage/timesheet/reopen` | `shop_id`, `week`, `user_id` |
| `GET manage/requests` | `shop_id` or nothing. `corrections`, `leave`, `phones` (`user`, `name`, `since`, `replaces`, `can_decide`), only those still waiting |
| `POST manage/corrections/{id}` | `approve`, `answer` |
| `POST manage/leave/{id}` | `approve`, `answer`. `approve: false` also calls off leave that was approved |
| `POST manage/phones/{user}` | `approve`: true makes the waiting phone theirs, false refuses it |
| `DELETE manage/phones/{user}` | Removes the phone and signs it out. The next one they sign in on becomes theirs |
| `GET manage/plan` | `shop_id`, `week`. `days`, `people` (with `leave`: dates), `shifts` (with `user_id`, `published`), `unpublished` |
| `POST manage/shifts` | `shop_id`, `user_id`, `date`, `start`, `end` (`HH:MM`; an end before the start is the next day), `note` |
| `POST manage/shifts/{id}` | The same without `shop_id` |
| `DELETE manage/shifts/{id}` | |
| `POST manage/plan/publish` | `shop_id`, `week`. Employees see the plan from now on and get a notice |
| `POST manage/plan/copy` | `shop_id`, `from`, `to`: weeks. Leaves out what does not fit, in `skipped` |
| `GET manage/announcements?page=` | Those one may change, with `readers` and `audience` |
| `POST manage/announcements` | `shop_id` or `null` for all branches (Super Admin only), `title`, `body` |
| `POST manage/announcements/{id}`, `DELETE ...` | |
| `GET manage/tasks` | `shop_id`, `date`. As above, and `lines` without `checked`, `people`, `repeat`, `weekdays`, `starts_on`, `ends_on`, `deleted`, `done_count`, `expected` and `runs`: `id`, `user`, `done_at`, `checked`, `note`, `photo` |
| `POST manage/tasks` | `shop_id`, `title`, `details`, `lines` (texts), `for`, `user_ids`, `repeat` (`once`, `daily`, `weekdays`), `weekdays` (1 Monday to 7), `starts_on`, `ends_on`, `due`, `needs_photo` |
| `POST manage/tasks/{id}`, `DELETE ...` | A deleted task stays in the past days |
| `GET manage/site` | `shop_id`. `code`, `url` (for the QR code and the NFC sticker), `qr` (an SVG), `latitude`, `longitude`, `from_address`, `radius`, `late_after` |
| `POST manage/site` | `latitude`, `longitude`, `radius` (50 to 1000 metres), `late_after` (0 to 60 minutes) |
| `POST manage/site/new-code` | The old QR code and stickers stop working at once |

Saving a shift that employees already see tells them about it. Refusals for shifts are `409` with `overlaps`, `on_leave` or `works_elsewhere`, and `422` with `too_long` (16 hours) or `other_branch` (does not work there), for changes to approved hours `409 approved`.

`from_address` is `true` while the branch's position only comes from its postcode. Then the app should offer "Use my position" to a manager who stands in the shop.
