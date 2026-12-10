# Booking reliability: implementation plan

Spec: "Booking Reliability: Cutting Cancellations & No-Shows" (29 Nov 2026).
Evidence: the hand-made report for Tuesday 8 Dec (Dr. Siham's clinic), which is what
this plan turns into a screen.

Status: **approved 2026-12-09**. Integration branch `feature/booking-reliability`; Phase 1 on `feature/booking-reliability-1-rules` (PR #43), Phase 2 on `feature/booking-reliability-2-call-list`.

## What the code already has (and how it changes the spec)

| Spec item | Already in the code | Effect on the plan |
| --- | --- | --- |
| 2-day booking window | `clinics.patient_booking_window_days` (default 5), separate from the secretary's `booking_window_days` | Phase 1 is a settings change plus a default change, no new logic |
| Ban | `OnlineBookingService` blocks after 2 no-shows in 30 days, behind `clinics.no_show_block_enabled`; manual block and lift exist; the public page already hides booking for a blocked patient | Points replace the count inside the same service; the block columns, lift and admin screens stay |
| Late vs early cancel | `bookings.cancelled_at`, `closed_by` (clinic / whatsapp / daily_job), `cancel_reason` (patient_cancelled / emergency / incomplete) | Cancel type can be **computed** from `cancelled_at` vs `start_at`. No new status needed |
| Three-part name | Required for new patients since 5e2af3c | Done |
| Patient profile | `patients` is unique on `(clinic_id, phone)`: one phone = one patient | The biggest change in the spec. It breaks `findByPhone`, WhatsApp reply routing and opt-out, which all assume one patient per phone |
| Overbooking | `SlotAvailabilityService::overlapsAnything` refuses any overlap; queue order is by `start_at` | Needs a capacity idea that does not exist today. Last phase |

Design choice that runs through the whole plan: **points, cooldowns and class are
derived from bookings when read, not stored as a ledger.** History is already on every
booking; a stored copy would drift. Only the ban flag stays stored (it already is), so a
lift has a moment to count from.

## Phases

The spec's order is kept with one change: **classification moves before the profile
work.** It only needs booking history, which exists per patient today, and it is what
produces the call list the secretary is currently getting by hand (the Tuesday report).
The profile phase then widens it from "one phone" to "all her phones".

### Phase 1: Rule changes (settings, small logic)
Verified when: at a clinic with the rules on, the public page offers 2 days, a late
canceller gets 48 h of no slots, and 1 no-show + 2 late cancels in 60 days blocks her.

#### Step 1.1: 2-day patient window (XS, no code)
- Acceptance: Dr. Siham's clinic set to 2 in the admin panel (Clinics → «مدة الحجز الذاتي مقدمًا (أيام)»); secretary window unchanged; the global default stays 5 so clinics without the rules do not move.
- Verify: `php artisan test --filter=BookingDays`
- Files: `config/clinic.php`, `app/Livewire/App/Settings/General.php` (show the patient window if not shown), tests.
- Blocked by: none

#### Step 1.2: Booking outcome reader (S)
- Acceptance: one class (`App\Services\V1\Reliability\BookingOutcomes`) turns a patient's bookings into `attended | early_cancel | late_cancel | no_show | not_counted`. Emergency, incomplete, bulk-cancelled days and clinic-initiated cancels are `not_counted`. Emergency visits count as attended (as in the report).
- Verify: `php artisan test --filter=ReliabilityRulesTest`
- Files: new service + unit tests; `config/clinic.php` (`reliability.late_cancel_hours = 5`).
- Blocked by: none

#### Step 1.3: Cooldowns on the public page (S)
- Acceptance: late cancel → 48 h, no-show → 72 h, 3 early cancels in 14 days → 48 h (skipped for Very committed once Phase 2 exists). During a cooldown the page shows no slots for her, the same way it does for a blocked patient. The secretary can still book her.
- Verify: `php artisan test --filter=OnlineBookingBlockedFlowTest`
- Files: `PatientBookingService.php`, `OnlineBookingService.php`, `app/Livewire/Patient/BookVisit.php`, tests.
- Blocked by: 1.2

#### Step 1.4: Points-based ban (S)
- Acceptance: no-show 2, late cancel 1, early 0; 4 points in a rolling 60 days blocks (two no-shows still block). Lift by hand as today, or automatically after 2 attended visits in a row booked by the clinic. `clinic:apply-no-show-blocks` uses points.
- Verify: `php artisan test --filter=OnlineBookingBlockTest`
- Files: `OnlineBookingService.php`, `ApplyNoShowBlocksCommand.php`, `OnlineBookingBlockReason` (add `points`), the WhatsApp cancel handler and close-day job (re-check after a late cancel too, not only after a no-show), lang files.
- Blocked by: 1.2

**Checkpoint:** ship Phase 1 to Dr. Siham's clinic only, then 2 weeks of data against the 14–28 Nov baseline.

### Phase 2: Classification and the daily call list
Verified when: the secretary opens tomorrow's list and it matches what the Tuesday report says for the same day.

#### Step 2.1: Class per patient (S)
- Acceptance: reliability = attended ÷ (attended + late cancels + no-shows) over the last 10 counted bookings; classes Very committed (3+ attended and ≥90%), Committed (70–89%), Not committed (<70%), New (no outcome). Ban is a separate flag. Computed on read, one query per day list.
- Verify: `php artisan test --filter=PatientClass`
- Files: `app/Enums/PatientClass.php`, `app/Services/V1/Reliability/PatientClassifier.php`, tests.
- Blocked by: 1.2

#### Step 2.2: Class and flag on booking cards and patient lookup (S)
- Acceptance: badge (class · banned) and a one-line reason ("حضرت 1 من 2 · غابت مرة من غير ما تبلّغ") on the queue card, the booking detail and the patient page, in the web app and the API.
- Verify: `php artisan test --filter=Queue` + screenshot of the queue screen
- Files: queue Livewire views, `Results/V1/...` for the API, lang files.
- Blocked by: 2.1

#### Step 2.3: Tomorrow's call list (M)
- Acceptance: a screen for the secretary with the report's sections: high risk, medium risk, new patients needing a call, committed (with "comes late" when average delay ≥ 40 min), and the risky time windows at the end of the day. Each row says what to do. Available from the evening before.
- Verify: `php artisan test --filter=CallList` + screenshot compared with the Tuesday PDF
- Files: new Livewire page under `app/Livewire/App/`, a service under `Reliability/`, lang files.
- Blocked by: 2.1

### Phase 3: Patient profile (one patient, many phones; one phone, many patients)
Verified when: a patient linked to a second number is blocked on both, and two sisters on one phone each keep their own record.

This is the riskiest phase: `patients` unique `(clinic_id, phone)` is assumed by
`PatientService::findByPhone`, the WhatsApp reply handler, opt-out, `person_key` and
the public page's verified-phone session. Done as expand → migrate → contract.

#### Step 3.1: Linked phones table (S, expand)
- Acceptance: `patient_phones (clinic_id, patient_id, phone, linked_by, linked_at)`; every existing patient gets its own phone as a row; nothing reads it yet.
- Verify: `php artisan test` + `migrate:rollback` works
- Blocked by: Phase 1 shipped

#### Step 3.2: Secretary links a phone (S)
- Acceptance: on the patient page the secretary adds or removes a phone; points, cooldown and ban are read across all linked phones at once.
- Blocked by: 3.1, 2.1

#### Step 3.3: Several patients on one phone (M, migrate + contract)
- Acceptance: drop the unique `(clinic_id, phone)`; the public page shows the names already on a verified phone and lets her pick or add one (cap per specialty); a new name on a phone that holds a banned or Not committed profile is flagged. WhatsApp replies still reach the right booking (they route by booking, not by phone).
- Blocked by: 3.2

### Phase 4: Detection
- 4.1 (S): Name match on new numbers: first two names after normalising (أ/إ/آ→ا, ة→ه, ى→ي, joined "عبد ال"), flag only against banned or Not committed profiles; "likely the same patient as…" card with both histories and a one-tap link.
- 4.2 (S): Device signal: a first-party random ID cookie on the booking page (not fingerprinting); same ID on a different number raises the flag.
- Gate: under 1 in 3 flags dismissed.
- Blocked by: Phase 3

### Phase 5: Smart overbooking
Verified when: a risky slot shows as free (public page and secretary), the second booking is stored as sharing it, the cap and spacing hold, and the pair is one position on the TV, the tracking page and the WhatsApp turn alert.

- 5.1 (M): Which slots open. `SharedSlots` decides, on read, which booked slots take a second booking: the host is a normal booking whose patient is not committed, banned, or has a possible match (Phase 3a/4); never in the first 2 slots of a period; never next to another shared slot (by booking order); at most `overbooking_daily_cap` (default 4) a day, existing pairs counted first, then earliest. `SlotAvailabilityService` marks the slot free when the new visit overlaps nothing but its host. Off unless the clinic's own switch `overbooking_enabled` is on.
  - Files: migration (`clinics.overbooking_enabled`, `clinics.overbooking_daily_cap`, `bookings.shares_slot_with`), `SlotAvailabilityService`, `Slot`, `BookingService`, `SharedSlots`, ClinicForm.
  - Blocked by: Phase 4
- 5.2 (S): One position. `QueuePositionService` counts a pair as one place, and the partner is never ahead of the other; the expected time still adds both visits. The TV shows a pair as one row with both names. The secretary's slot grid marks a shared slot «مشترك»; the queue card shows the partner.
  - Blocked by: 5.1
- Gate: under 1 collision (both came) per clinic per week.

## Decision log

| Decision | Chosen | Why |
| --- | --- | --- |
| Points, cooldowns, class | Computed from bookings on read | History already exists; no ledger to drift or back-fill |
| Classification before profiles | Yes | Needs no schema change and gives the secretary the call list now |
| Late-cancel line | 5 h, its own setting, not the WhatsApp cancel cutoff | Different question: the cutoff decides who may cancel by WhatsApp |
| Device signal | First-party cookie, not a fingerprint | Enough for "same browser, new number"; no fingerprinting library |
| Rollout | Behind the existing per-clinic switch (`no_show_block_enabled`, now labelled «قواعد الالتزام بالمواعيد»), Dr. Siham's clinic first | Same pattern as the no-show block |
| Order | Classification + call list before patient profiles | Approved 2026-12-09 |
| Window | Only the patient window drops to 2; the secretary keeps hers | Approved 2026-12-09. Set per clinic in the admin panel, global default unchanged so only clinics with the rules move |
| Which cancels count | Patient cancels only. Emergency (postpone / cancelled days), incomplete, and the new reason `clinic` («العيادة ألغت», picked by the secretary) never count | Approved 2026-12-09 |
| Rebooking | A cancel with another booking made within 30 minutes either side is not counted | Matches how the Tuesday report treated visit-type and time changes |
| Pause | Silent: the same closed screen as a hand block, with the clinic's phone, no reason | Approved 2026-12-09 |
| Ban message | A points ban names its reason (missed or cancelled late) | Same as the old no-show ban, which already named it |
| Class with 90%+ but under 3 visits | Committed | The spec's ranges leave this gap; Very committed needs 3 visits, so a perfect newcomer still gets her call |
| Call list sections | Not committed or banned → high; Committed with a past miss → watch; New → new; rest → committed | Mirrors the Tuesday report's sections on the spec's classes |
| Call list day | Tomorrow by default; today and the day after one tap away | The report is made the evening before |
| Phase 2 scope cut | The report's "risky time windows" block and the mobile API for the call list are left out | Not needed to make the calls; revisit after the clinic uses the screen |
| One patient on two numbers | Link the two files, never merge: each keeps its number, code and visits; the class, points, pauses and ban read all linked files | Decided 2026-12-09 (merging was offered with undo; the clinic chose linking). Replaces the plan's "patient_phones" table |
| Who links | The secretary, after an alert; nothing is linked automatically | Decided 2026-12-09 |
| Name match | Full name, three parts or more, normalised (NameKey) | Decided 2026-12-09, over first-two-names, for fewer alerts |
| Where the alert shows | Patient page (with «نفس المريض» / «مش نفس المريض»), calls screen note, queue pill | Decided 2026-12-09 |
| "Not the same" | Stored, so the pair is never raised again; unlinking a mistaken link does the same | Avoids asking twice |
| Messages | Go to the number of the file the booking is on, which is the number she booked from | Decided 2026-12-09; follows from linking instead of merging |
| Mobile lookup with several patients on a phone (3b) | Keep `patient`, add `patients` | Decided 2026-12-09 |
| Person key | Stays with the patient file | Decided 2026-12-09 |
| WhatsApp opt-out on a shared phone (3b) | Applies to the whole phone | Decided 2026-12-09 |
| Who is booking on a shared phone (3b) | Public page asks «لمن هذا الحجز؟» when the typed name is not on the number; a matching name is picked without asking; the choice is kept with the OTP proof on the server | A tampered request on a shared number is refused with `PATIENT_NOT_CHOSEN` |
| Names per phone (3b) | 3, 6 at a children's clinic (`patients_per_phone`); `PHONE_FULL` past that | Stops one phone collecting names to get round a ban |
| Person key of a second person on a phone (3b) | From the number and the normalised name (`PersonKey::forShared`); the first patient keeps the phone's key | A mother and child share a number, not a key |
| Profile edit to a number another patient has (3b) | Still refused (`DUPLICATE_PHONE`) | Moving a file onto a shared phone is rare and easy to get wrong; booking someone new there is the supported path |
| Secretary booking another name on a known number (3b) | Must pick a patient on the number or tick «شخص جديد على نفس الرقم»; the API without `new_patient` keeps booking the matching or newest patient | Web never guesses; older apps keep working |
| Abuse guard (3b) | A new name on a number whose other patient is banned or not committed goes to «high» on the calls screen with a note | Not refused: usually a real child |
| Name match in Phase 4 (4.1) | Kept at the full three-part name from 3a, not the plan's first two names | The 3a decision; 3a already raises every same-name file on another number, so 4.1 needed nothing more |
| Device signal (4.2) | Random first-party cookie on the booking page, stored on the booking as a keyed hash; raised only when one of the two files is banned or not committed, and never between files on the same number | Same browser on another number is ordinary for a family; the abuse case is a risky file coming back on a new number |
| Privacy policy | Names the booking-page cookie | It lists what is collected |
| Overbooking switch (5) | Its own per-clinic switch, off by default, cap 4 next to it | Decided 2026-12-09; turned on per clinic once no-show numbers justify it |
| Who takes the second booking (5) | Public page and secretary; the secretary sees «مشترك» | Decided 2026-12-09 |
| Telling the second patient (5) | Not told; same position as the first | Decided 2026-12-09, as the spec |
| TV and "ahead" count (5) | A pair is one position: one TV row with both names; neither is ahead of the other | Decided 2026-12-09, as the spec |
| Risky host (5) | Not committed, banned, or a possible match, read when availability is asked | Same signals as the calls screen; computed on read like the rest |
| Pair record (5) | `bookings.shares_slot_with` on the second booking | Needed for one position and for counting collisions; a cancelled host leaves the second alone |
| Risky time windows (6) | Two or more bookings in a row (by time), all in «high»; shown at the end of the calls screen and in the API (`risky_window_min_bookings`, default 2) | Built after Phase 5 on "continue"; the report's own rule was not written down, so this is the simplest reading of "the doctor may wait with nobody to see" |
| Call list on the mobile app (6) | `GET /calls?in=0..2` at the app's branch, `queue.manage`, the same rows, actions, notes and windows as the web screen | One source (CallList) for both |
| Legacy API fields | `counted_no_shows`, `threshold`, `window_days` kept; `points`, `points_threshold`, `paused_until` added | Older app builds keep working |

## Not yet specified
- Nothing open. The gates (dismissed flags, collisions) are measured after rollout.

## Always / Never
- Always: the secretary can book anyone by hand; detection never blocks a booking; every rule behind a per-clinic switch.
- Never: deposits, national ID, changes to queue order or the TV in Phases 1–4.

## Progress

| Phase | Status |
| --- | --- |
| 1 Rule changes | built, tests green; waiting for review and for the clinic switch |
| 2 Classification + call list | built, tests green; PR stacked on Phase 1 |
| 3a Linking files (one patient, several numbers) | built, tests green; PR stacked on Phase 2 |
| 3b Several patients on one phone | built, tests green; PR stacked on Phase 3a |
| 4 Detection | built, tests green; PR stacked on Phase 3b. Gate (under 1 in 3 flags dismissed) measured after rollout |
| 5 Smart overbooking | built, tests green; PR stacked on Phase 4. Off per clinic until switched on; gate (under 1 collision a week) measured after rollout |
| 6 Risky windows + call list API | built, tests green; PR stacked on Phase 5 |
