# API contract: Booking Reliability (PR #50)

What the staff app needs to know about the Booking Reliability changes:
one new endpoint, new fields on existing responses, new enum values, one
new request flag and new error codes. Full field-by-field detail is in
[openapi.yaml](openapi.yaml) and [README.md](README.md); this page is the
summary of what changed.

**Compatibility.** Every change is additive. No field was removed or
renamed, no type changed, and no request that works today is refused after
this release. An older app build keeps working, but two things can reach it
that it has not seen before:

- new **enum values** (`points` as a block reason, `clinic` as a cancel
  reason): show `display` as is when `value` is unknown, never fail on it;
- **two bookings at the same time** (smart overbooking), when the clinic
  switches it on.

**Per-clinic switches.** Each feature is switched on per clinic by the
platform admin, and every switch is **off** for every clinic until then.
Off means the clinic works as it did before this release:

| Switch (admin panel) | Off means |
|---|---|
| Patient classes and the calls screen | `GET /calls` → 403 `FEATURE_DISABLED`; `online_booking.reliability.class` is `null` and `online_booking.classes_enabled` is `false` |
| Duplicate file alerts | No «same full name on another number» matches; files already linked stay linked |
| Several patients on one number | One patient per number: `phone_full` is `true` once a number has a patient, `new_patient` is ignored and a known number books its patient |
| Same-browser detection | The booking page sets no cookie and no `device` match is raised |
| «قواعد الالتزام بالمواعيد», smart overbooking | As before this change (already per clinic) |

The app should read `classes_enabled` and hide the calls screen and class
pills when it is `false`, and show the "who is booking" choice only when
`patients` has more than one entry or `phone_full` is `false`.

## 1. Summary of changes

| # | Where | Change | Kind |
|---|---|---|---|
| 1 | `GET /calls` | The confirmation calls for a day, riskiest first | **New endpoint** |
| 2 | `POST /patients/lookup` | `patients[]`, `phone_full` | New fields |
| 3 | `POST /bookings`, `POST /waiting-list` | `new_patient` (request) | New optional field |
| 4 | `POST /bookings`, `POST /waiting-list` | `PHONE_FULL` (422), `PATIENT_NOT_CHOSEN` (409) | New errors |
| 5 | `GET /slots` | `slots[].shared` | New field |
| 6 | Every booking (`BookingCard`) | `shares_slot_with` | New field |
| 7 | `POST /bookings/{id}/cancel` | `reason: clinic` accepted | New enum value |
| 8 | `cancel_reason` on bookings | can be `clinic` | New enum value |
| 9 | `GET /patients/{id}` → `online_booking` | `points`, `points_threshold`, `paused_until`, `reliability{…}` | New fields |
| 10 | `online_booking.reason` | can be `points` | New enum value |
| 11 | `online_booking.window_days` | now 60 (was 30) | Value change |
| 12 | `online_booking.counted_no_shows`, `threshold` | kept, marked legacy | Deprecated |
| 13 | `online_booking.classes_enabled`; `reliability.class` nullable | Per-clinic switch | New field |
| 14 | `GET /calls` | `FEATURE_DISABLED` (403) while the clinic's classes are off | New error |

All endpoints are under `/api/v1`, use the usual envelope
(`status`, `message`, `data`) and the usual `{value, display}` pairs.

---

## 2. `GET /calls` (new)

The confirmation calls for one day at the app's branch. The same list as
the web app's calls screen.

- **Ability:** `queue.manage`
- **Query:** `in` (integer, optional): `0` today, `1` tomorrow (**default**),
  `2` the day after. Anything else is `VALIDATION_FAILED` (422).

**Response** (real output, `Accept-Language: ar`):

```json
{
  "status": "success",
  "message": "تم تحميل قائمة المكالمات",
  "data": {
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
              "id": 1,
              "code": "60001",
              "name": "عزه السيد حسن",
              "phone": { "value": "+201814651845", "display": "01814651845" }
            },
            "class": { "value": "not_committed", "display": "غير ملتزم" },
            "summary": "حضور 0 من 1 · عدم حضور 1",
            "action": {
              "value": "call_warn_no_show",
              "display": "مكالمة + تنبيه إن الغياب من غير ما تبلّغ ممكن يمنع الحجز أونلاين"
            },
            "notes": [],
            "shares_slot_with": null
          }
        ]
      },
      { "key": "watch", "title": "ملتزمين فاتهم ميعاد قبل كده — متابعة", "rows": [] },
      { "key": "new", "title": "جداد — مكالمة تأكيد", "rows": [ "…" ] },
      { "key": "committed", "title": "ملتزمين", "rows": [ "…" ] }
    ],
    "risky_windows": [
      {
        "from": { "value": "17:00", "display": "5:00 م" },
        "to": { "value": "17:40", "display": "5:40 م" },
        "booking_ids": [2, 4]
      }
    ]
  }
}
```

### Fields

| Field | Type | Notes |
|---|---|---|
| `date` | `{value, display}` | The day listed |
| `total` | int | Rows across all sections |
| `sections[]` | array | Always all four, always in this order: `high`, `watch`, `new`, `committed`. A section can have no rows |
| `sections[].key` | string | See *Sections* below |
| `sections[].title` | string | Translated heading; show as is |
| `rows[].booking_id` | int | Open the booking with `GET /bookings/{id}` |
| `rows[].start_time` | `{value, display}` \| null | Null for a booking without a time |
| `rows[].visit_type` | `{id, name}` \| null | |
| `rows[].patient.phone` | `{value, display}` \| null | Full number, for the call button |
| `rows[].class` | `{value, display}` | `very_committed`, `committed`, `not_committed`, `new` |
| `rows[].summary` | string | One line to show as is, e.g. «حضور 2 من 3 · عدم حضور 1» |
| `rows[].action` | `{value, display}` \| null | What to do; null when nothing is needed |
| `rows[].notes[]` | `{value, display}[]` | Extra warnings; show each `display` |
| `rows[].shares_slot_with` | int \| null | Set on the second booking of a shared slot |
| `risky_windows[]` | array | Runs of 2+ high-risk bookings in a row, in time order |
| `risky_windows[].from` / `to` | `{value, display}` | Start of the first booking / end of the last |
| `risky_windows[].booking_ids` | int[] | The bookings in the run |

### Sections

| `key` | Who |
|---|---|
| `high` | Not committed, banned from online booking, or a new name on a number whose other patient is risky |
| `watch` | Committed, but missed or cancelled late before |
| `new` | No history yet |
| `committed` | Everyone else |

### `action.value`

`call`, `call_warn_no_show`, `call_warn_late_cancel`, `confirm_call`,
`remind_on_time`. Show `display`; the value is for icons or analytics.

### `notes[].value`

`check_visit_type`, `message_failed`, `blocked`, `shared_phone_risky`,
`shared_slot`, `possible_match`. Show `display`.

To mark a row as called, use the existing `POST /bookings/{id}/contacted`.

---

## 3. Several patients on one phone

A phone can now hold several patients (a mother and her children), each
with their own file and code: **3 per number, 6 at a pediatrics clinic**,
at a clinic with «أكتر من مريض على نفس الرقم» switched on. Everywhere else a
number holds one patient, as before: `phone_full` is `true` as soon as the
number has a patient and `new_patient` is ignored.

### `POST /patients/lookup`: new fields

```json
{
  "found": true,
  "phone": { "value": "+201012225521", "display": "01012225521" },
  "patient": { "id": 12, "code": "SAAH5521", "name": "سارة أحمد", "visits_count": 3, "online_booking_blocked": false },
  "patients": [
    { "id": 12, "code": "SAAH5521", "name": "سارة أحمد" },
    { "id": 40, "code": "YOMO5521", "name": "يوسف محمد حسن" }
  ],
  "phone_full": false
}
```

| Field | Type | Notes |
|---|---|---|
| `patients[]` | `{id, code, name}[]` | Everyone on the number, oldest first. `[]` when `found` is false |
| `phone_full` | bool | No room for another patient on this number |

`patient` is unchanged in shape. It is the file whose name matches the
typed `name` (spelling normalised: «عزة» = «عزه»), or else the newest file
on the number.

**What the app should do:** when `patients` has more than one entry and the
typed name matches none of them, show the list and let the secretary pick
one (book with that name), or choose «شخص جديد على نفس الرقم» (book with
`new_patient: true`). Hide that choice when `phone_full` is true.

### `POST /bookings`: new request field

| Field | Type | Default | Notes |
|---|---|---|---|
| `new_patient` | bool | `false` | Create a new file under `patient_name` on a number that already has patients |

Without it, a known number books the patient whose name matches
`patient_name`. With one patient on the number, a differing name still books
that patient (a typo, or a correction with `update_patient_name`), as before.
With **several** patients on the number and none of them named, the booking
is refused with `PATIENT_NOT_CHOSEN` rather than guessed. With `new_patient`,
a name already on the number still books that file, so a double tap never
makes a duplicate.

### New errors

| Code | HTTP | When |
|---|---|---|
| `PHONE_FULL` | 422 | `new_patient: true` with a name not on a number that already holds the maximum |
| `PATIENT_NOT_CHOSEN` | 409 | Several patients on the number, `patient_name` is none of them, and no `new_patient`. `error.details.patients` lists them (`{id, code, name}`): let the secretary pick one, or send `new_patient: true` |

Both apply to `POST /bookings` and to the staff `POST /waiting-list`, which
takes the same name, phone and `new_patient` flag.

---

## 4. Smart overbooking (shared slots)

When a clinic switches it on («حجز إضافي على مواعيد الغياب المتوقع», off by
default), a slot held by a likely no-show can take a second booking.

### `GET /slots`: new field

```json
{ "start_time": { "value": "11:00", "display": "11:00 ص" }, "is_available": true, "shared": true, "after_midnight": false }
```

| Field | Type | Notes |
|---|---|---|
| `slots[].shared` | bool | Free only because a likely no-show holds it. Show «مشترك». `is_available` is `true`; book it like any other slot |

### Bookings: new field

| Field | Type | Notes |
|---|---|---|
| `shares_slot_with` | int \| null | On the second booking of a pair: the first booking's id. Null otherwise |

Present on every booking card (`POST /bookings`, `GET /bookings/{id}`,
queue, calendar).

**What the app should expect:** two bookings with the same `start_time`.
They are one place in the line: if both come, the one booked first goes in
first. Show «موعد مشترك مع …» on the card when `shares_slot_with` is set.

---

## 5. Cancel reasons

`POST /bookings/{id}/cancel` now accepts two reasons:

| `reason` | Meaning |
|---|---|
| `patient_cancelled` | The patient asked. Counts against the patient (a late cancel is 1 point) |
| `clinic` | **New.** The clinic cancelled (the doctor cannot come, booked by mistake). Never counts against the patient |

`emergency` and `incomplete` are still system-only and rejected here.
`cancel_reason` on a booking can therefore now read `clinic`.

---

## 6. `GET /patients/{id}` → `online_booking`

```json
"online_booking": {
  "allowed": false,
  "blocked_at": { "value": "2026-12-01T20:00:00+02:00", "display": "8:00 م" },
  "reason": { "value": "points", "display": "تكرار عدم الحضور أو الإلغاء المتأخر" },
  "points": 4,
  "points_threshold": 4,
  "paused_until": null,
  "counted_no_shows": 2,
  "threshold": 2,
  "window_days": 60,
  "rule_enabled": true,
  "classes_enabled": true,
  "reliability": {
    "class": { "value": "not_committed", "display": "غير ملتزم" },
    "summary": "حضور 0 من 2 · عدم حضور 2",
    "attended": 0,
    "no_shows": 2,
    "late_cancels": 0,
    "early_cancels": 0,
    "rate": 0,
    "average_delay_minutes": null,
    "linked_patients": [],
    "possible_matches": [
      {
        "id": 31,
        "name": "عزه السيد حسن",
        "code": "60031",
        "phone": { "value": "+201099990000", "display": "01099990000" },
        "reasons": ["name", "device"]
      }
    ]
  }
}
```

| Field | Type | Status | Notes |
|---|---|---|---|
| `reason.value` | string | **New value** | `points` (the rules), `no_shows` (blocks set before this release), `manual` |
| `points` | int | New | Points counted now: no-show 2, late cancel 1, inside the window, after the last lift |
| `points_threshold` | int | New | Points that block (4). Show «`points` من `points_threshold`» |
| `paused_until` | `{value, display}` \| null | New | A short pause after a late cancel (48 h), a no-show (72 h) or a third early cancel in 14 days (48 h). `allowed` stays `true` during a pause |
| `window_days` | int | **Value change** | Now 60 (was 30) |
| `counted_no_shows`, `threshold` | int | **Deprecated** | Kept for older builds. Use `points` / `points_threshold` |
| `classes_enabled` | bool | New | Whether the clinic shows patient classes (a platform switch, off by default) |
| `reliability.class` | `{value, display}` \| null | New | `very_committed` (3+ attended and 90%+), `committed` (70%+), `not_committed` (under 70%), `new`. `null` when `classes_enabled` is `false` |
| `reliability.summary` | string | New | Show as is |
| `reliability.attended`, `no_shows`, `late_cancels`, `early_cancels` | int | New | Over her last 10 counted bookings |
| `reliability.rate` | int \| null | New | 0–100; null for `new` |
| `reliability.average_delay_minutes` | int \| null | New | Average minutes late (negative = early) |
| `reliability.linked_patients[]` | `{id, name, code, phone}[]` | New | Her files on other numbers that the clinic linked; class, points and ban read them all |
| `reliability.possible_matches[]` | above + `reasons[]` | New | Maybe the same person, not yet decided. `reasons`: `name` (with duplicate alerts on), `device` (with same-browser detection on). Decided on the web app only, for now |

The `reliability` block is returned whether or not `rule_enabled` is on.

### The rules, for the app's help text

- **Points:** no-show 2, late cancel (under 5 hours before) 1, early cancel 0.
  Cancels with reason `clinic` or `emergency` never count, nor a cancel
  followed within 30 minutes by a new booking.
- **Ban:** 4 points inside 60 days, at a clinic with the rules on. It closes
  only the public booking page; the clinic still books her normally.
- **Lift:** the clinic lifts it (`POST /patients/{id}/online-booking`, as
  before), or it lifts on its own after her last 2 visits since the ban were
  both attended and booked by the clinic. After a lift, points start again
  from 0.
- **Class:** attended ÷ (attended + no-shows + late cancels) over her last 10.

---

## 7. Error codes added

| Code | HTTP | Raised by the staff API |
|---|---|---|
| `PHONE_FULL` | 422 | Yes |
| `PATIENT_NOT_CHOSEN` | 409 | Yes: `POST /bookings`, `POST /waiting-list`. The public web page raises it too |
| `FEATURE_DISABLED` | 403 | Yes: `GET /calls` at a clinic whose patient classes are off |

## 8. Not in the API (web only, for now)

- Deciding a possible match («نفس المريض» / «مش نفس المريض») and unlinking files.
- The clinic switches («قواعد الالتزام بالمواعيد», smart overbooking and its
  daily cap, patient classes and calls, duplicate file alerts, several
  patients on one number, same-browser detection): admin panel, platform
  admin only.
