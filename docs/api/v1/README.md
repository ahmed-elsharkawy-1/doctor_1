# API v1 — contract for the Flutter app

Base URL: `{host}/api/v1`

## Reading it in the browser

With the app running:

```
http://127.0.0.1:8000/docs/api
```

Rendered from `openapi.yaml` on every refresh — edit the spec and reload.
The raw JSON is at `/docs/api/openapi.json`.

Off in production unless `API_DOCS_ENABLED=true`. Needs no login, so keep it
that way on a public host.

## Machine-readable spec

| File | What it is |
|---|---|
| [`openapi.yaml`](openapi.yaml) | **The source of truth.** OpenAPI 3.1, all documented public endpoints. |
| [`doctor1.postman_collection.json`](doctor1.postman_collection.json) | Generated. Import into Postman. |
| [`doctor1.postman_environment.json`](doctor1.postman_environment.json) | Generated. `base_url`, `token`, `locale`. |
| [`booking-reliability-contract.md`](booking-reliability-contract.md) | What the Booking Reliability release (PR #50) changed in the API: new endpoint, fields, enum values and errors, with examples. |

### Using it in Postman

1. **Import** → drag both JSON files in.
2. Pick the **"Doctor 1 — local"** environment, set `base_url`.
3. Run **Auth → Sign in**. A test script saves the token into the collection,
   so every other request is authenticated from then on — nothing to paste.

Every request arrives with a filled-in body and example query values.

> Postman can also import `openapi.yaml` directly, but you lose the token
> capture and the environment. Import the generated files instead.

### Regenerating

```bash
php artisan api:postman
```

Edit `openapi.yaml`, never the collection — it is overwritten. A test fails if
a route is missing from the spec, if the spec documents a route that no longer
exists, or if the committed collection is stale.

### For the Flutter team

`openapi.yaml` generates a typed Dart client:

```bash
npx @openapitools/openapi-generator-cli generate \
  -i docs/api/v1/openapi.yaml -g dart-dio -o ../doctor1_app/lib/api
```

Worth doing — the envelope and the `value`/`display` pairs are tedious to hand-write.

---

Covers **Phase 0 (auth)**, **Phase 1 (clinic settings)**, **Phase 2 (booking)**,
**Phase 3 (queue & postpone)**, **Phase 4 (patients)** and **reports** — the
complete v1 API.

---

## 1. Conventions

### Headers

| Header | Value | Notes |
|---|---|---|
| `Accept` | `application/json` | Required |
| `Accept-Language` | `ar` \| `en` | **Always send it.** Controls `message` and every `display` field. Defaults to `ar`; anything unrecognised falls back to the account's stored language. |
| `Authorization` | `Bearer {token}` | Everything except `POST /auth/login` |

### Response envelope

Every response is one of exactly three shapes — including 404s and 500s.

**Success** — `200`, or `201` on create

```json
{ "status": "success", "message": "تم حفظ الحجز", "data": { } }
```

**Error** — `400 401 403 404 409 500`

```json
{
  "status": "error",
  "message": "الميعاد ده محجوز بالفعل",
  "error": { "code": "SLOT_UNAVAILABLE", "details": null, "fields": null }
}
```

**Validation** — `422`

```json
{
  "status": "error",
  "message": "برجاء مراجعة البيانات المدخلة",
  "error": {
    "code": "VALIDATION_FAILED",
    "details": null,
    "fields": { "duration_minutes": ["..."] }
  }
}
```

Rules:

- `status` is the string `success` or `error` — never a number.
- `data` appears only on success; `error` only on failure. The three keys inside
  `error` always exist; unused ones are `null`.
- **Branch on `error.code`, never on `message`.** Codes are stable; messages are
  localised prose meant to be shown to the user as-is.
- `details` carries structured context for a few errors (documented per endpoint).

### `value` + `display` pairs

Anything rendered as text arrives pre-formatted, so the app never re-implements
Arabic formatting:

```json
"start_time": { "value": "13:00", "display": "1:00 م" }
"date":       { "value": "2026-08-12", "display": "12 أغسطس 2026" }
"price":      { "value": "300.00", "display": "300.00 ج.م" }
"role":       { "value": "secretary", "display": "سكرتيرة" }
"day_of_week":{ "value": 0, "display": "السبت" }
```

Use `value` for logic and for sending back; show `display`.

### Clinic scope

The clinic is derived from the token. **No endpoint accepts `clinic_id`** — a
record belonging to another clinic returns `404`, never someone else's data.

### Days of the week

`0 = السبت (Saturday)` … `6 = الجمعة (Friday)`. Saturday-first, not Sunday-first.

---

## 2. Auth

### `POST /auth/login`

Rate limited to 10/minute. No token required.

```json
{ "email": "doctor@doctor1.test", "password": "password", "device_name": "pixel-8" }
```

`device_name` is optional and labels the token so one device can be signed out
alone.
`email` is the shared clinic login email.

**200**

```json
{
  "status": "success",
  "message": "تم تسجيل الدخول",
  "data": {
    "title": "عيادة د. سارة",
    "token": "3|xxxxxxxx"
  }
}
```

| Code | HTTP | When |
|---|---|---|
| `INVALID_CREDENTIALS` | 401 | Wrong email **or** wrong password — deliberately indistinguishable |
| `ACCOUNT_INACTIVE` | 403 | Account deactivated |
| `FORBIDDEN_ROLE` | 403 | A super-admin account; they use the web panel, not the app |
| `VALIDATION_FAILED` | 422 | |

### `POST /auth/logout`

Revokes **only the calling token**. Other devices stay signed in. `data` is `null`.

### `abilities`

Drives what the app shows. Present values:

| Ability | Meaning |
|---|---|
| `bookings.manage` | New booking, edit, cancel |
| `queue.manage` | Advance queue status |
| `patients.view` | Search and history |
| `settings.manage` | Settings screen |
| `prices.view` | See and set prices |
| `reports.view` | Revenue and retention (§13) |

---

## 3. Bootstrap

### `GET /bootstrap`

One call on launch. Everything the settings and booking screens need.

**200 → `data`**

```json
{
  "clinic": {
    "id": 1, "name": "عيادة د. سارة", "address": "...",
    "phone": { "value": "+201012345678", "display": "01012345678" },
    "specialty": "نساء وتوليد",
    "timezone": "Africa/Cairo", "country_code": "EG",
    "booking_window_days": 7, "first_visit_only_days": 60, "slot_step_minutes": 10,
    "patient_arrival_lead_minutes": 30,
    "patient_arrival_lead_minute_options": [15, 20, 30, 45, 60]
  },
  "visit_types": [ /* §4 */ ],
  "schedule":    [ /* §5, always 7 entries, Saturday first */ ],
  "holidays":    [ /* §6 */ ],
  "abilities": ["..."],
  "user": { "id": 4, "name": "نور محمد", "role": "secretary" }
}
```

---

## 4. Visit types

`price` and `needs_price` are **absent entirely** for callers without
`prices.view` — not `null`. Check for the key, don't check for a value.

```json
{
  "id": 3,
  "name": "كشف",
  "duration_minutes": 20,
  "is_active": true,
  "is_new_patient_type": true,
  "sort_order": 0,
  "price": { "value": "300.00", "display": "300.00 ج.م" },
  "needs_price": false
}
```

`is_new_patient_type` marks the clinic's "this is a new concern" visit type —
usually كشف. Booking a **returning** patient under it is what raises the
visit-type mismatch warning (§9). Exactly one visit type per clinic carries the
flag; setting it on another moves it rather than duplicating it.

`needs_price` is `true` while the price is still zero — a newly provisioned
clinic starts this way, and revenue is meaningless until it's set.

| Method | Path | Notes |
|---|---|---|
| `GET` | `/visit-types` | `?include_hidden=1` to also return hidden ones. Returns `{ "items": [...] }` |
| `POST` | `/visit-types` | `{ name, duration_minutes, price? }` → `201` |
| `PUT` | `/visit-types/{id}` | Same body. Full replacement, not a patch. |
| `DELETE` | `/visit-types/{id}` | **Hides** it — never deletes. Returns the updated record with `is_active: false`. |

A secretary may create and rename visit types; any `price` she submits is
**silently ignored**, and the existing price is preserved.

| Code | HTTP | When |
|---|---|---|
| `VISIT_TYPE_NOT_FOUND` | 404 | Unknown id, or belongs to another clinic |
| `VISIT_TYPE_DUPLICATE_NAME` | 400 | Another *active* type already has this name. A hidden one does not block reuse. |
| `VISIT_TYPE_LAST_ACTIVE` | 400 | Hiding the last active type — at least one must remain or booking becomes impossible |

Validation: `name` required, ≤100 chars · `duration_minutes` 5–480 ·
`price` ≥ 0.

---

## 5. Schedule

### `GET /schedule` → `{ "days": [...] }`

Always all seven days, Saturday first, whether open or not.

```json
{
  "day_of_week": { "value": 0, "display": "السبت" },
  "is_open": true,
  "periods": [
    {
      "id": 12,
      "start_time": { "value": "13:00", "display": "1:00 م" },
      "end_time":   { "value": "15:00", "display": "3:00 م" }
    },
    {
      "id": 13,
      "start_time": { "value": "17:00", "display": "5:00 م" },
      "end_time":   { "value": "21:00", "display": "9:00 م" }
    }
  ]
}
```

### `PUT /schedule/{day}`

`{day}` is `0`–`6`. **Replaces the whole day** — send every period you want kept.

```json
{
  "is_open": true,
  "periods": [
    { "start_time": "13:00", "end_time": "15:00" },
    { "start_time": "17:00", "end_time": "21:00" }
  ]
}
```

Period `id`s are **not stable** across a save — they are recreated each time.
Never hold onto one.

Closing a day (`is_open: false`) drops its periods, whatever you send.

| Code | HTTP | When |
|---|---|---|
| `SCHEDULE_DAY_NOT_FOUND` | 404 | `{day}` outside 0–6 |
| `SCHEDULE_PERIOD_INVALID` | 400 | An open day with no periods, a period with `end_time` = `start_time`, or an overnight period that closes after `06:00`. `details` carries the offending period. |
| `SCHEDULE_PERIOD_OVERLAP` | 400 | Two periods overlap (`details.first` / `details.second`), or a period starts before an overnight period has closed (`details.day`, `details.closes_at`, `details.period`). |

Back-to-back periods (`09:00–12:00` then `12:00–15:00`) are allowed.
Times are `HH:mm`, 24-hour. Max 6 periods per day.

#### Periods that run past midnight

An `end_time` earlier than `start_time` means the period closes the next
morning: Monday `19:00`–`03:00` is one evening.

- Every booking in it belongs to Monday — the 01:00 ones included. They are on
  Monday's queue, in Monday's reports, and the patient is told Monday.
- It must close by `06:00`, so a typo like `09:00`–`05:00` is refused rather
  than read as a 20-hour day.
- Until it closes, nothing else may start: no other Monday period before
  `03:00` (Monday's `01:00` would mean two different times), and Tuesday
  cannot open before `03:00` (two days' bookings would share the same minutes).
- Between midnight and `03:00`, the clinic's "today" is still Monday: the
  queue opens on Monday and Monday's slots stay bookable. The hourly close-out
  leaves Monday alone until the period has ended.
- The app never works this out itself. A period that runs past midnight comes
  back with `ends_next_day: true` (show "ينتهي اليوم التالي"), and every slot,
  hold, booking, call-list row and history visit past midnight carries
  `after_midnight: true` (show "بعد منتصف الليل" next to the time). Keep those
  on the `date` the API returns — never move them to the next day.

---

## 6. Holidays

One-off closures on top of the weekly schedule.

```json
{ "id": 7, "date": { "value": "2026-08-12", "display": "12 أغسطس 2026" }, "note": "سفر" }
```

| Method | Path | Notes |
|---|---|---|
| `GET` | `/holidays` | Upcoming only. `?include_past=1` for all. Returns `{ "items": [...] }` |
| `POST` | `/holidays` | `{ date, note?, force? }` → `201` |
| `DELETE` | `/holidays/{id}` | `data` is `null` |

| Code | HTTP | When |
|---|---|---|
| `HOLIDAY_ALREADY_EXISTS` | 409 | That date is already a holiday |
| `HOLIDAY_HAS_BOOKINGS` | 409 | Patients are still booked that day — see below |
| `HOLIDAY_NOT_FOUND` | 404 | Unknown id, or another clinic's |

### Closing a day that has bookings

Refused by default, with the count so you can warn properly:

```json
{
  "status": "error",
  "message": "في 3 حجز في اليوم ده. أجّلي المريضات الأول أو أكّدي إضافة الإجازة.",
  "error": {
    "code": "HOLIDAY_HAS_BOOKINGS",
    "details": { "bookings_count": 3, "date": "2026-08-12" },
    "fields": null
  }
}
```

Show the count, then either send the patients to the postpone flow, or retry
with `"force": true`. Forcing does **not** cancel anything — those bookings stay
until they're postponed.

Cancelled and completed bookings never block a holiday.

---

## 7. General settings

### `PUT /settings/general`

All fields optional; send only what changed.

```json
{ "booking_window_days": 7, "first_visit_only_days": 60, "patient_arrival_lead_minutes": 30 }
```

Returns the full clinic object (same shape as `bootstrap.clinic`).

- `booking_window_days` — 1–90. How far ahead booking opens.
- `first_visit_only_days` — 1–730. A patient with one visit older than this
  counts as "never returned" in retention.
- `patient_arrival_lead_minutes` — one of `15`, `20`, `30`, `45`, `60`.
  How many minutes before appointment time the patient is asked to arrive.

---

## 8. Booking

### `GET /bookings/calendar` — bookings calendar

Dense day strip plus sparse date-keyed booking cards. `status=` filters cards only; counts always describe the whole day.

```json
{
  "range": { "from": "2026-08-08", "to": "2026-08-14" },
  "days": [
    {
      "date": { "value": "2026-08-08", "display": "8 أغسطس 2026" },
      "day_of_week": { "value": 0, "display": "السبت" },
      "day_number": 8,
      "is_open": true,
      "is_holiday": false,
      "online_booking_closed": false,
      "is_today": true,
      "counts": {
        "total": 4,
        "normal_count": 3,
        "emergency_count": 1,
        "booked": 2,
        "arrived": 0,
        "with_doctor": 0,
        "done": 1,
        "cancelled": 1,
        "no_show": 0
      }
    }
  ],
  "bookings": { "2026-08-08": [{ "...": "booking card" }] }
}
```

- `is_open` is already false on a holiday — check `is_holiday` only to show
  "إجازة" rather than a date.
- `online_booking_closed: true` means the clinic closed the day to the public
  booking page **at this branch**. `is_open` stays true because the clinic
  still books it. Show the switch on the day: `PUT /online-closed-days/{date}`
  with `{ "closed": true }` closes it and `{ "closed": false }` opens it
  again, at the branch the call acts on (`X-Branch-Id`, as for the calendar).
  Other branches keep their own state. A day already over is refused with
  `SLOT_OUTSIDE_WINDOW`.
- Booking cards are sorted in the order the doctor calls: `with_doctor`
  first; then the line — emergencies that have arrived (by arrival time),
  emergencies still on the way, then every normal booking **by appointment
  time, arrived or not** (same time: booked first); then `done`, `cancelled`,
  `no_show`. Arriving early does not move a patient up, and arriving late does
  not move them down — the same order the patient's tracking page and
  `GET /queue/search` count by. Keep the server's order; do not re-sort.
  `/home` and the postpone list use the same order.
- `normal_count` / `emergency_count` drive the "حالات عادية" / "حالة طارئة"
  counters in the design.

### `GET /slots?date=&visit_type_id=`

**Both parameters are required, and the slot list changes with the visit
type** — a 30-minute procedure offers fewer start times than a 10-minute
follow-up. Re-fetch whenever the secretary changes the type.

```json
{
  "date": { "value": "2026-08-08", "display": "8 أغسطس 2026" },
  "is_open": true,
  "closed_reason": null,
  "visit_type": { "id": 3, "name": "كشف", "duration_minutes": 20 },
  "available_count": 9,
  "slots": [
    {
      "start_time": { "value": "09:00", "display": "9:00 ص" },
      "end_time":   { "value": "09:20", "display": "9:20 ص" },
      "is_available": false
    }
  ]
}
```

**Unavailable slots are returned, not omitted** — render them greyed and struck
through, as in the mockup.

When the day yields nothing, `is_open` is `false`, `slots` is `[]`, and
`closed_reason` explains it:

| `closed_reason.value` | Meaning |
|---|---|
| `weekly_closed` | Not a working day |
| `holiday` | One-off closure |
| `outside_window` | Past, or beyond `booking_window_days` |

Rules the server applies, so the app doesn't have to:

- Start times step by the clinic's `slot_step_minutes`, or by the visit's
  length when that is not set.
- **A clinic can give a date its own visit length** (for example 20 minutes on
  a few busy days instead of the usual 10). On that date every visit type
  takes that length: `visit_type.duration_minutes` here reports it, the slots
  follow it, and a booking made for that date is saved with it. Never assume
  a visit type's length from another day — read it from this response.
- A visit must **finish** inside the period — 11:50 is not offered for a
  20-minute visit when the clinic closes at 12:00.
- A slot is unavailable if it overlaps any existing booking of **any** visit
  type. Cancelled bookings free their slot; completed ones do not.
- Touching is fine: a visit starting exactly when another ends is available.
- On a day whose period runs past midnight, the list carries on after 23:xx
  with `00:00`, `00:20`… in time order. Those slots belong to the `date` you
  asked for: book them with that same `date` and the `start_time` shown. Each
  carries `after_midnight: true`.

### `POST /patients/lookup`

Call as soon as the phone is complete. `name` and `visit_type_id` are optional,
so it can be called again as the form fills in.

```json
{ "phone": "01012225521", "name": "سارة أحمد", "visit_type_id": 3 }
```

**200**

```json
{
  "found": true,
  "phone": { "value": "+201012225521", "display": "01012225521" },
  "patient": { "id": 12, "code": "SAAH5521", "name": "سارة أحمد", "visits_count": 3 },
  "patients": [
    { "id": 12, "code": "SAAH5521", "name": "سارة أحمد" },
    { "id": 40, "code": "YOMO5521", "name": "يوسف محمد حسن" }
  ],
  "phone_full": false,
  "is_returning": true,
  "name_conflict": false,
  "visit_type_mismatch": true,
  "last_visit": {
    "date": { "value": "2026-07-02", "display": "2 يوليو 2026" },
    "visit_type": { "id": 4, "name": "إعادة" }
  },
  "upcoming_booking": {
    "id": 88,
    "date": { "value": "2026-07-10", "display": "10 يوليو 2026" },
    "start_time": { "value": "19:30", "display": "7:30 م" },
    "after_midnight": false,
    "visit_type": { "id": 4, "name": "إعادة" },
    "source": { "value": "patient_web", "display": "حجز ذاتي" },
    "status": { "value": "booked", "display": "محجوز" }
  }
}
```

These flags drive the UI:

| Flag | Meaning | What to show |
|---|---|---|
| `found` | The phone is already on file | Prefill the name |
| `name_conflict` | The typed name differs from the stored one | Ask: keep the stored name, or correct it — then send `update_patient_name: true` |
| `visit_type_mismatch` | A returning patient is being booked under the "new concern" type | The inline warning with "تصحيح" / "تأكيد" |
| `upcoming_booking` (not null) | The patient already has a visit still to come (`booked`, not yet begun), often booked on the website before phoning | A warning naming its day, time and source. **Do not block**: the secretary decides whether to book another |

Phones are normalised — `01012225521`, `+201012225521` and `00201012225521`
are the same number. A patient belongs to one clinic; another clinic's patient
is never returned.

**Several patients on one number.** A mother books for herself and her
children from one phone, each with their own file. `patients` lists everyone
on the number, oldest first (empty when `found` is false). `patient` is the
one whose name matches the typed `name` (spelling normalised: «عزة» = «عزه»),
or else the newest file on the number — kept for apps that read only
`patient`. When the typed name is none of `patients`, show the list and let
the secretary pick one, or book someone new on the same number with
`new_patient: true` on `POST /bookings`. `phone_full` is true when the number
already holds as many patients as the clinic allows (3; 6 at a children's
clinic): a new one is then refused with `PHONE_FULL` (422). Several patients
on one number is a per-clinic platform switch, off by default: without it a
number holds one patient as before, `phone_full` is true once it has one,
and `new_patient` is ignored (the number's patient is booked).

`INVALID_PHONE_NUMBER` (422) when the number cannot be parsed.

### `POST /bookings`

Normal slot booking:

```json
{
  "patient_name": "سارة أحمد",
  "phone": "01012225521",
  "visit_type_id": 3,
  "date": "2026-08-08",
  "booking_kind": "normal",
  "start_time": "09:00",
  "notes": null,
  "update_patient_name": false
}
```

Emergency queue booking, matching the "هل هذا حجز طارىء؟" screen:

```json
{
  "patient_name": "سارة أحمد",
  "phone": "01012225521",
  "visit_type_id": 3,
  "date": "2026-08-08",
  "booking_kind": "emergency",
  "patient_location": "inside_clinic"
}
```

- The patient is created if the phone is new, and reused if it is known — the
  ID code is generated once and never changes. On a number with several
  patients, the one whose name matches `patient_name` is booked; when none
  matches, `PATIENT_NOT_CHOSEN` (409, with `error.details.patients`) asks
  which, rather than guessing. `new_patient: true` books somebody new on a
  known number instead (see `POST /patients/lookup`); `PHONE_FULL` (422) when
  the number is full. One patient on the number is booked whatever the name,
  as before.
- `update_patient_name: true` replaces the stored name. Without it a differing
  name is ignored, so a typo cannot quietly rewrite the record.
- `booking_kind` defaults to `normal`. Normal bookings require `start_time`.
- Emergency bookings require `patient_location` (`inside_clinic` or `on_way`)
  and must not send `start_time`. They do not block a time slot.
- `inside_clinic` emergency bookings are created as `arrived` and enter the
  queue immediately. `on_way` emergency bookings are created as `booked`; call
  `POST /bookings/{id}/status {"to":"arrived"}` when the patient arrives.

**201 → `data`**

```json
{
  "id": 88,
  "status": { "value": "booked", "display": "محجوزة" },
  "cancel_reason": null,
  "booking_kind": { "value": "normal", "display": "حجز عادي" },
  "patient_location": null,
  "patient": {
    "id": 12, "code": "SAAH5521", "name": "سارة أحمد",
    "phone": { "value": "+201012225521", "display": "01012225521" }
  },
  "visit_type": { "id": 3, "name": "كشف", "duration_minutes": 20 },
  "date": { "value": "2026-08-08", "display": "8 أغسطس 2026" },
  "start_time": { "value": "09:00", "display": "9:00 ص" },
  "end_time": { "value": "09:20", "display": "9:20 ص" },
  "queue_entered_at": null,
  "notes": null,
  "price": { "value": "300.00", "display": "300.00 ج.م" }
}
```

`price` appears only for callers with `prices.view`. `visit_type.duration_minutes`
is the value **snapshotted at booking time**, not the visit type's current one.

| Code | HTTP | When |
|---|---|---|
| `SLOT_UNAVAILABLE` | 409 | Overlaps an existing booking |
| `SLOT_OUTSIDE_WORKING_HOURS` | 409 | Not an offered start time, or the visit would run past closing |
| `CLINIC_CLOSED_THAT_DAY` | 409 | Weekly closed, or a holiday. `details.reason` distinguishes them |
| `SLOT_OUTSIDE_WINDOW` | 409 | Past, or beyond the booking window |
| `VISIT_TYPE_NOT_FOUND` | 404 | Unknown, or another clinic's |
| `VISIT_TYPE_INACTIVE` | 400 | Hidden visit type |
| `INVALID_PHONE_NUMBER` | 422 | |

### `GET /bookings/{id}` · `PUT /bookings/{id}`

`PUT` takes the **same body as create** — it is a full replacement, and it
re-runs the whole availability check. The booking never conflicts with itself.

Editable while `booked` or `arrived` only. Once the patient is with the doctor
it must be completed, not edited:

| Code | HTTP | When |
|---|---|---|
| `BOOKING_NOT_FOUND` | 404 | Unknown, or another clinic's |
| `BOOKING_NOT_EDITABLE` | 400 | Status is `with_doctor`, `done` or `cancelled`. `details.status` says which |

Changing the visit type re-snapshots price and duration, and moves `end_time`.
Changing the phone moves the booking to a different patient.

---


### `GET /calls`

The confirmation calls for a day (`queue.manage`): `?in=0` today, `1`
tomorrow (default), `2` the day after, at the app's branch. The same list
as the web calls screen. `FEATURE_DISABLED` (403) at a clinic whose patient
classes are off (a per-clinic platform switch, off by default; the patient's
`online_booking.classes_enabled` says which).

- `sections`: `high`, `watch`, `new`, `committed`, in that order, each with
  a translated `title` and its `rows`. A row has `booking_id`, `start_time`,
  `visit_type`, `patient` (with the full `phone` for the call button),
  `class`, `summary`, `action` (`{value, display}` or null) and `notes`
  (each `{value, display}`), and `shares_slot_with` (set on the second
  booking of a shared slot).
- `risky_windows`: runs of two or more high-risk bookings in a row, with
  `from`, `to` and their `booking_ids`: times the doctor may be left
  waiting with nobody to see.

```json
{
  "date": { "value": "2026-12-08", "display": "8 ديسمبر 2026" },
  "total": 4,
  "sections": [
    {
      "key": "high",
      "title": "غير ملتزمين — مكالمة الصبح",
      "rows": [
        {
          "booking_id": 2,
          "start_time": { "value": "17:00", "display": "5:00 م" },
          "visit_type": { "id": 1, "name": "كشف" },
          "patient": {
            "id": 1, "code": "60001", "name": "عزه السيد حسن",
            "phone": { "value": "+201814651845", "display": "01814651845" }
          },
          "class": { "value": "not_committed", "display": "غير ملتزم" },
          "summary": "حضور 0 من 1 · عدم حضور 1",
          "action": { "value": "call_warn_no_show", "display": "مكالمة + تنبيه إن الغياب من غير ما تبلّغ ممكن يمنع الحجز أونلاين" },
          "notes": [],
          "shares_slot_with": null
        }
      ]
    },
    { "key": "watch", "title": "ملتزمين فاتهم ميعاد قبل كده — متابعة", "rows": [] },
    { "key": "new", "title": "جداد — مكالمة تأكيد", "rows": [] },
    { "key": "committed", "title": "ملتزمين", "rows": [] }
  ],
  "risky_windows": [
    { "from": { "value": "17:00", "display": "5:00 م" }, "to": { "value": "17:40", "display": "5:40 م" }, "booking_ids": [2, 4] }
  ]
}
```

Full field list, sections, actions and notes:
[booking-reliability-contract.md](booking-reliability-contract.md#2-get-calls-new).

### Smart overbooking

When a clinic has it on, a slot held by a likely no-show (a patient who is
not committed, banned, or flagged as a possible duplicate file) takes a
second booking. Never the first two slots of a period, never two shared
slots side by side, and at most the clinic's daily cap (4 by default).

- `GET /slots`: such a slot is `is_available: true` with `shared: true`.
  Show «مشترك»; booking it works like any other slot.
- Booking: `shares_slot_with` on the second booking is the first one's id.
  The two are one place in the line (tracking page, TV, WhatsApp turn
  alert). If both come, the first booked goes in first.
- The public booking page offers the slot as an ordinary one.

## 9. Booking Status

Cards are ordered as described under the calendar (§ above): the doctor's
calling order, by appointment, emergencies first. There is no `queue_position`; `arrived_at` is still returned for future wait-time reporting.

### `available_actions`

The server tells you which buttons the card may show, so the transition rules
live in one place:

| Action | Endpoint | Label |
|---|---|---|
| `call` | `tel:` link | (phone icon) |
| `confirm_attendance` | `POST /bookings/{id}/confirm-attendance` | أكد الحضور |
| `whatsapp` | `POST /bookings/{id}/message` | واتساب |
| `edit` | `PUT /bookings/{id}` | تعديل |
| `no_show` | `POST /bookings/{id}/status` `{"to":"no_show"}` | لم تحضر |
| `cancel` | `POST /bookings/{id}/cancel` `{"reason":"patient_cancelled"}` | إلغاء |

`confirm_attendance` appears only for `booked` cards whose patient has not
confirmed yet. `no_show` appears only for `booked` and `arrived`. `cancel` appears for
`booked`, `arrived`, and `with_doctor`; it disappears once the booking is
`done`, `cancelled`, or `no_show`.

**Confirm every one of these with a dialog before calling it** — that is a rule
across the whole app, not a per-screen choice.

### Transitions

Each returns the updated booking card.

```
booked --arrived--> arrived --with_doctor--> with_doctor --done--> done
booked/arrived --no_show--> no_show
```

| Code | HTTP | When |
|---|---|---|
| `INVALID_STATUS_TRANSITION` | 409 | Skipping a step, or advancing a finished booking. `details.from`, `details.to`, `details.expected` |
| `BOOKING_NOT_CANCELLABLE` | 400 | Cancelling a booking that is already `done`, `cancelled`, or `no_show` |
| `BOOKING_NOT_FOUND` | 404 | |

`POST /bookings/{id}/status` takes required `to`. A status never moves before the visit's day (`BOOKING_NOT_TODAY`, 409). A past day can be corrected within the last 7 days — no message is sent and no arrival or call-in time is invented; older is `BOOKING_TOO_OLD` (409). `POST /bookings/{id}/cancel` takes `reason: patient_cancelled` (the patient asked) or `clinic` (the clinic cancelled it; never held against the patient). `emergency` and `incomplete` are system-set and rejected with `VALIDATION_FAILED`. A booking can be cancelled until it is completed.

Cancelling **frees the slot immediately**, whatever the reason.

### `POST /bookings/{id}/confirm-attendance`

For a patient who never answered the WhatsApp reminder. The secretary calls
them, they say they are coming, and she taps "أكد الحضور". No body. Returns the
updated booking card.

- `patient_response.value` becomes `confirmed`, the same value a WhatsApp
  Confirm stores, and `patient_response.display` reads "أكدت الحضور بالتليفون".
- `patient_response_source` is `clinic` (it is `whatsapp` for a button tap).
- The booking stays `booked`, and the patient is sent nothing.
- Already confirmed (on WhatsApp, or by the clinic earlier): nothing changes,
  and the card comes back as it is.
- A Cancel the patient taps on WhatsApp later still cancels the booking.

| Code | HTTP | When |
|---|---|---|
| `BOOKING_NOT_CONFIRMABLE` | 409 | The booking is no longer `booked` (arrived, done, cancelled, no-show). `details.status` |
| `BOOKING_NOT_FOUND` | 404 | |

### `GET /queue/search?q=&limit=`

Finds a patient in **today's** queue as the secretary types — call it on every
keystroke for an autocomplete. `q` (at least 2 characters) matches a name
fragment, the patient code, or the last 4+ digits of the phone. `limit`
defaults to 10, at most 20. Matches come first in line first.

```json
{
  "date": "2026-09-03",
  "total": 17,
  "items": [
    {
      "booking": { "id": 88, "patient": { "name": "سارة أحمد" }, "...": "the usual queue card" },
      "place": 10,
      "ahead": 9,
      "ahead_normal": 8,
      "ahead_emergency": 1,
      "behind": 5,
      "with_doctor": 1,
      "total": 16,
      "expected_at": { "value": "13:40", "display": "1:40 م" },
      "is_next": false
    }
  ]
}
```

The numbers are the patient tracking page's own, so the two never disagree:
emergencies count as ahead once they are in the clinic; a normal patient
booked later never does, even after arriving early. The patient already with the doctor is **not** in
`ahead` — they are `with_doctor` — but the rest of their visit is in
`expected_at`, and `is_next` stays false until the room is free.
Each match's `with_doctor + place + behind` is its own `total` — the line that
patient waits in. The top-level `total` is everyone in today's queue, so it is
larger by any emergency not yet in the clinic. Finished, cancelled and no-show visits are never returned.

---

## 10. Postpone & the call list

Postpone cancels bookings and gives the secretary a worklist. WhatsApp template
broadcasts are handled separately through `/broadcasts`.

### `GET /postpone/candidates?date=`

Today's patients still in play (`booked` + `arrived`) — the multi-select list
behind "مريضات محددة". Same row shape as the call list below.

### `POST /postpone`

```json
{ "date": "2026-08-08", "booking_ids": [88, 91] }
```

Omit `booking_ids` entirely for "كل المريضات". `date` defaults to today.

Cancels them with reason `emergency`, frees their slots, and returns the call
list plus `postponed_count`.

`NOTHING_TO_POSTPONE` (400) when the selection is empty — including when the
only patient left is already with the doctor, who is never postponed.

### `GET /rebooking-list`

Everyone postponed and not yet rebooked. Reachable any time from the
home-screen banner — `awaiting_rebooking_count` on the queue drives it.

```json
{
  "items": [
    {
      "booking_id": 88,
      "patient": { "id": 12, "code": "SAAH5521", "name": "سارة أحمد",
                   "phone": { "value": "+201012225521", "display": "01012225521" } },
      "visit_type": { "id": 3, "name": "كشف" },
      "original_date": { "value": "2026-08-08", "display": "8 أغسطس 2026" },
      "original_start_time": { "value": "09:00", "display": "9:00 ص" },
      "contacted": false,
      "contacted_at": null
    }
  ]
}
```

Phones are **unmasked** here — every row has a call action.

### Working the list

1. **`POST /bookings/{id}/contacted`** — ticks "تم الاتصال" so the secretary
   keeps her place. It does not rebook anyone.
2. **`POST /bookings`** with **`rebooking_for_booking_id`** set to the old
   booking's id. That links the replacement and drops the patient off the list.
   Without it she stays on the list forever.

`BOOKING_NOT_FOUND` (404) if that booking isn't actually awaiting rebooking.

---

## 11. End of day

A scheduled job closes out days that have finished, on **each clinic's own
clock**:

| Left in status | Becomes |
|---|---|
| `booked` | `cancelled` / `no_show` |
| `arrived`, `with_doctor` | `cancelled` / `incomplete` |

Neither counts toward revenue. Nothing today or in the future is ever touched.
The app needs no handling for this beyond re-reading the queue.

---

## 12. Patients

### `GET /patients?q=&per_page=`

`q` is optional — an empty search lists everyone. It matches:

- part of a **name**
- the start of an **ID code**
- the **last digits of a phone** (4 or more), since the secretary usually has
  the number in front of her

Paginated (§6.5), default 15 per page, capped at 50.

```json
{
  "items": [
    {
      "id": 12,
      "code": "SAAH5521",
      "name": "سارة أحمد",
      "phone": { "value": "+201012225521", "display": "0101***5521" },
      "visits_count": 3,
      "online_booking_blocked": false
    }
  ],
  "meta": { "current_page": 1, "last_page": 2, "per_page": 15, "total": 18 }
}
```

**Phones are masked here** — there is no call action on a search result.
`visits_count` counts real visits only; cancellations and no-shows are excluded.

### `GET /patients/{id}`

The patient's page: who she is, a summary, and every visit newest first.

```json
{
  "patient": {
    "id": 12,
    "code": "SAAH5521",
    "name": "سارة أحمد",
    "phone": { "value": "+201012225521", "display": "01012225521" },
    "registered_at": { "value": "2026-05-10", "display": "10 مايو 2026" }
  },
  "summary": {
    "visits_count": 3,
    "no_show_count": 1,
    "cancelled_count": 2,
    "first_visit": { "value": "2026-05-10", "display": "10 مايو 2026" },
    "last_visit":  { "value": "2026-07-02", "display": "2 يوليو 2026" },
    "last_no_show": { "value": "2026-06-20", "display": "20 يونيو 2026" },
    "online_bookings_count": 2,
    "clinic_bookings_count": 4
  },
  "online_booking": {
    "allowed": false,
    "blocked_at": { "value": "2026-06-21 05:00:00", "display": "5:00 ص" },
    "reason": { "value": "points", "display": "تكرار عدم الحضور أو الإلغاء المتأخر" },
    "points": 4,
    "points_threshold": 4,
    "paused_until": null,
    "counted_no_shows": 2,
    "threshold": 2,
    "window_days": 60,
    "rule_enabled": true,
    "classes_enabled": true
  },
  "visits": [
    {
      "booking_id": 88,
      "date": { "value": "2026-07-02", "display": "2 يوليو 2026" },
      "start_time": { "value": "09:00", "display": "9:00 ص" },
      "visit_type": { "id": 4, "name": "إعادة", "duration_minutes": 10 },
      "status": { "value": "done", "display": "تم" },
      "cancel_reason": null,
      "notes": null,
      "price": { "value": "150.00", "display": "150.00 ج.م" }
    }
  ]
}
```

- **The phone is unmasked here** — this screen has a call action.
- `visits` includes **cancellations and no-shows**, each with its
  `cancel_reason`. A pattern of them is exactly what the secretary wants to
  see; distinguish them by `status`.
- `visit_type.duration_minutes` is the **snapshot** from when the visit was
  booked, so an old visit reads as it was, not as the visit type reads now.
- `price` appears only for callers with `prices.view`.

`PATIENT_NOT_FOUND` (404) for an unknown id, or another clinic's patient.

### Online booking: allowed or blocked

A patient can be kept off the **public booking page** (`/{slug}/book`). It
never affects the app: the clinic books a blocked patient by phone exactly as
before, and a booking they already have is kept.

- **Automatic (the reliability rules):** at a clinic whose rules are on
  (`rule_enabled`), a no-show is 2 points and a late cancel (the patient
  cancelling under 5 hours before) 1; an early cancel costs nothing. At
  `points_threshold` points inside the last `window_days` days (4 in 60) the
  patient is blocked, `reason.value` `points` (older blocks read `no_shows`).
  Two visits in a row booked by the clinic and attended lift it on their own.
  Cancels with reason `clinic` or `emergency` never count, nor a cancel
  followed within 30 minutes by a new booking (a change of time).
- **Pause:** a late cancel closes the page for 48 hours, a no-show for 72,
  a third early cancel inside 14 days for 48. `paused_until` says when it
  ends (null when none); `allowed` stays true, because nothing is stored.
- `counted_no_shows` and `threshold` (2 no-shows) are kept for older builds;
  show `points` of `points_threshold`.
- `reliability`: her class from the last 10 counted bookings (early cancels
  left out): `very_committed` (3+ attended, 90%+), `committed` (70%+),
  `not_committed` (under 70%) or `new` (nothing yet), with a one-line
  `summary` to show as is. Shown whatever `rule_enabled` says. The class
  is `null` at a clinic without patient classes (`classes_enabled` false,
  a platform switch that is off by default); the counts and `summary` are
  still there.
  `reliability.linked_patients` are her files on other numbers the clinic
  said are her: the class, points, pauses and ban read them all, and a ban
  on any of them shows here as hers. `reliability.possible_matches` are
  files on another number that may be her, not yet decided (decided on the
  web app's patient page for now). Each has `reasons`: `name` (the same full
  name, where the clinic has duplicate file alerts on) and/or `device`
  (booked online from the same browser, where one of the two files is
  banned or not committed, and the clinic has same-browser detection on).
- **By hand:** the clinic can block anyone (`reason.value` is `manual`),
  whether the rule is on or not.
- **Lifting:** the clinic allows them again. No-shows before that moment stop
  counting, so the patient starts clean.

Where to show it:

- `online_booking` on `GET /patients/{id}` — the status, why, and how close the
  rules are (`points` of `points_threshold`, and `paused_until`). Show the
  switch here.
- `online_booking_blocked: true` on every booking's `patient` (queue cards,
  calendar, booking details), on `POST /patients/lookup`'s `patient`, and on
  search results — show a small "ممنوع من الحجز أونلاين" badge.

#### `PUT /patients/{id}`

Corrects the patient's name and phone from their page. Send both:

```json
{ "name": "منى أحمد", "phone": "01098765432" }
```

Answers with the whole patient file, the same as `GET /patients/{id}`. A phone
that already belongs to another patient at this clinic is refused with
`DUPLICATE_PHONE` (422); `details` has that patient's `patient_id`, `name` and
`code`, and the message names them. The two files are never merged. Needs
`bookings.manage`.

Every change is kept in `patient_detail_changes`: the old and new name and
phone, who changed them, and where (`patient_page`, or `booking` when the
secretary confirms a corrected name with `update_patient_name`). A side that
did not change is null, and a save that changes nothing writes no row.
`GET /patients/{id}` (and this endpoint's answer) lists them as
`detail_changes`, newest first, each with `source`, `changed_by` and
`changed_at`. Show them on the patient's page.

#### `POST /patients/{id}/online-booking`

```json
{ "allowed": true }
```

`true` lifts a block, `false` blocks by hand. Returns
`{ "online_booking": { ... } }` in the shape above. Needs `bookings.manage`
(doctor and secretary). `PATIENT_NOT_FOUND` (404) for another clinic's patient.

### WhatsApp messages on or off

`whatsapp` on `GET /patients/{id}`:

```json
"whatsapp": {
  "enabled": false,
  "stopped": true,
  "stopped_at": { "value": "2026-11-19T18:40:00+02:00", "display": "..." },
  "stopped_by": { "value": "patient", "display": "بطلب من المريض على واتساب" }
}
```

- `enabled: false` + `stopped: true`: messages were stopped, by the clinic or
  by the patient replying «إيقاف» on WhatsApp.
- `enabled: false` + `stopped: false`: the patient never agreed to messages.
- A stop holds through new bookings. Only the switch below turns it back on.

#### `POST /patients/{id}/whatsapp`

```json
{ "enabled": false }
```

`false` stops every WhatsApp message to the patient, `true` turns them back on
(only when the patient asks). Returns `{ "whatsapp": { ... } }`. Needs
`bookings.manage`. `PATIENT_NOT_FOUND` (404) for another clinic's patient.

---

## 13. Reports

Both require `reports.view`, which the clinic account has.

There is no web dashboard for a clinic — the doctor runs everything from the
app. The admin panel belongs to the platform operator alone.

### `GET /reports/revenue`

Three periods, each already compared against **the same span** of the previous
one: on the 8th, `this_month` covers 8 days and is compared against the first 8
days of last month. Never a partial period against a complete one.

```json
{
  "currency": "ج.م",
  "periods": {
    "today": {
      "total": { "value": "400.00", "display": "400.00 ج.م" },
      "completed_visits": 1,
      "from": { "value": "2026-08-08", "display": "8 أغسطس 2026" },
      "to":   { "value": "2026-08-08", "display": "8 أغسطس 2026" },
      "comparison": {
        "label": "مقارنة بإمبارح",
        "previous_total": { "value": "200.00", "display": "200.00 ج.م" },
        "previous_visits": 1,
        "difference": { "value": "200.00", "display": "200.00 ج.م" },
        "change_percent": 100,
        "direction": "up"
      }
    },
    "this_week":  { },
    "this_month": { }
  },
  "daily": [
    { "date": { "value": "2026-08-01", "display": "1 أغسطس 2026" },
      "total": { "value": "0.00", "display": "0.00 ج.م" } }
  ]
}
```

- `change_percent` is **`null`** when the previous period earned nothing —
  growth from zero is not a percentage. Show the previous total instead.
- `direction` is `up` / `down` / `flat`, for the arrow and colour.
- `daily` covers this month day by day **with no gaps**, zeros included, so it
  can be plotted directly.
- Counts **completed visits only**, at the price recorded when each was booked.
  Cancellations and no-shows are worth nothing, and a later price change never
  rewrites a past total.

> With fixed prices and no payment tracking in v1, this is *expected* revenue
> from completed visits, not cash collected. Label the screen accordingly.

### `GET /reports/retention?period=`

`period` is one of `this_week`, `this_month` (default), `last_90_days`,
`last_365_days`. The response echoes the list, so the app can build its own
selector without hardcoding it.

```json
{
  "period": {
    "value": "last_365_days",
    "display": "آخر سنة",
    "from": { "value": "2025-08-09", "display": "9 أغسطس 2025" },
    "to":   { "value": "2026-08-08", "display": "8 أغسطس 2026" }
  },
  "available_periods": [
    { "value": "this_week", "display": "الأسبوع ده" }
  ],

  "cohort_size": 14,
  "returned_count": 4,
  "return_rate": 28.6,

  "first_visit_only_count": 3,
  "maturing_count": 7,
  "maturity_days": 60,

  "visits_in_period": 21,
  "total_patients": 16
}
```

Read it this way:

| Field | Meaning |
|---|---|
| `cohort_size` | Patients whose **first** completed visit fell in the period |
| `returned_count` | How many of them came back at least once |
| `return_rate` | Percentage, or **`null`** when the cohort is empty — not `0` |
| `first_visit_only_count` | Seen once, and their visit was more than `maturity_days` ago |
| `maturing_count` | Seen once, but still recent enough that they might return |
| `visits_in_period` | Completed visits in the window, all patients |

`maturing_count` matters: a patient seen last week has not "never returned",
she just has not returned **yet**. Counting her as churn would make the first
month's number meaningless. Show the two separately.

`UNKNOWN_REPORT_PERIOD` (422) for anything else, with `details.allowed`
listing the valid values.

---

## 14. Error code index

| Code | HTTP |
|---|---|
| `VALIDATION_FAILED` | 422 |
| `INVALID_CREDENTIALS` | 401 |
| `ACCESS_TOKEN_MISSING` | 401 |
| `ACCOUNT_INACTIVE` | 403 |
| `FORBIDDEN_ROLE` | 403 |
| `CLINIC_NOT_ASSIGNED` | 403 |
| `CLINIC_INACTIVE` | 403 |
| `RESOURCE_NOT_FOUND` | 404 |
| `VISIT_TYPE_NOT_FOUND` | 404 |
| `VISIT_TYPE_DUPLICATE_NAME` | 400 |
| `VISIT_TYPE_LAST_ACTIVE` | 400 |
| `SCHEDULE_DAY_NOT_FOUND` | 404 |
| `SCHEDULE_PERIOD_INVALID` | 400 |
| `SCHEDULE_PERIOD_OVERLAP` | 400 |
| `HOLIDAY_ALREADY_EXISTS` | 409 |
| `HOLIDAY_HAS_BOOKINGS` | 409 |
| `HOLIDAY_NOT_FOUND` | 404 |
| `SLOT_UNAVAILABLE` | 409 |
| `SLOT_OUTSIDE_WORKING_HOURS` | 409 |
| `SLOT_OUTSIDE_WINDOW` | 409 |
| `CLINIC_CLOSED_THAT_DAY` | 409 |
| `VISIT_TYPE_INACTIVE` | 400 |
| `BOOKING_NOT_FOUND` | 404 |
| `BOOKING_NOT_EDITABLE` | 400 |
| `INVALID_PHONE_NUMBER` | 422 |
| `DUPLICATE_PHONE` | 422 |
| `PHONE_FULL` | 422 |
| `PATIENT_NOT_CHOSEN` | 409 |
| `FEATURE_DISABLED` | 403 |
| `INVALID_STATUS_TRANSITION` | 409 |
| `BOOKING_NOT_CANCELLABLE` | 400 |
| `BOOKING_NOT_CONFIRMABLE` | 409 |
| `NOTHING_TO_POSTPONE` | 400 |
| `NOTHING_TO_CANCEL` | 409 |
| `BULK_CANCEL_DAYS_INVALID` | 422 |
| `BRANCH_NOT_FOUND` | 404 |
| `PATIENT_NOT_FOUND` | 404 |
| `UNKNOWN_REPORT_PERIOD` | 422 |
| `INTERNAL_SERVER_ERROR` | 500 |

Codes are only ever added, never renamed. Treat an unrecognised code as a
generic failure and show `message`.
