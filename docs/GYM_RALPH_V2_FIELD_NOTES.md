# NextRep V2 — Gym Ralph Field Notes

> A living field journal for observations discovered through real training, conversational coaching, and the NextRep integration.

**Status:** Active  
**Started:** 30 November 2026  
**Primary repository:** `davidoliver1984/nextrep-unified`  
**Maintainers:** Athlete/Founder, Gym Ralph, and Dev Ralph  
**First design principle:** The software should adapt to the athlete, not the athlete to the software.

## Purpose

Capture evidence from day-to-day use before it gets flattened into a generic feature backlog. Each note should distinguish:

- what actually happened;
- what the athlete intended;
- what NextRep stored;
- what the UI displayed;
- what Gym Ralph inferred or decided;
- the smallest useful V2 improvement or acceptance test.

This file is a product and domain journal, not an authority to change training data, programme structure, or application code. Gym Ralph should continue to request explicit confirmation before writes and amendments.

## Integration facts and invariants

### Canonical exercises and athlete aliases

Conversational names must resolve to stable canonical exercise IDs. Never guess when several candidates exist. Athlete-specific aliases should only be saved after the athlete explicitly confirms the mapping.

| Conversational name | Canonical exercise | ID | Observed resolution on 30 Nov 2026 |
|---|---|---:|---|
| Smith bench | Smith machine bench press | 1054 | Correct canonical candidate, but still returned as fuzzy/unconfirmed; register the athlete alias after explicit confirmation. |
| V-bar pushdown | V-Bar Triceps Pushdown | 3015 | Confirmed athlete alias; resolves exactly. |
| farmers | Farmer’s Walk | 3005 | Confirmed athlete alias; resolves exactly. |
| incline DB | Incline dumbbell bench press | 1109 | Correct historical exercise, but the short phrase still returned fuzzy/unconfirmed; candidate for an explicitly confirmed alias. |
| upright dips | Bodyweight Triceps Dip | 2968 | Confirmed athlete alias; resolves exactly. |

V2 implication: aliases belong to the athlete, point to canonical IDs, retain confirmation/provenance metadata, and should be available consistently to search, logging, templates, and coaching endpoints.

### Set grouping

Group only **identical consecutive sets**. “Identical” means the set fields relevant to the exercise and display are the same, including weight, repetitions or duration, set type, weight convention, side, and other meaningful qualifiers.

Do not group merely because the exercise is the same. Do not group identical sets separated by a different set. Preserve performance order.

Observed V1 compatibility convention: separate entries were required when weight, repetitions, or set type differed. A workout amendment expanded nine grouped exercise entries into 17 display entries while preserving the actual set count.

V2 acceptance examples:

- `26 kg × 11`, then `26 kg × 6` → two displayed rows.
- `35 kg × 11`, then `35 kg × 7` → two displayed rows.
- two consecutive, otherwise identical `24 kg × 10` working sets → may display as `2 × 10`.
- identical sets separated by a warm-up, drop set, or different performance → must not be merged across the interruption.

### Set types and display semantics

- Warm-up sets need a visible **WU** badge and must remain distinguishable from working volume.
- Bodyweight sets should display **BW**, not `0 kg`, blank weight, or an inferred external load.
- Added weight, assistance, total load, per-hand load, machine setting, and pure bodyweight are different conventions and must not be collapsed.
- Timed work must display its duration. The 30 November farmer’s carry was stored correctly as one 85-second effort but the UI displayed `1×0`; expected display is `1×85s`.
- Duration, distance, repetitions, and load should be first-class dimensions rather than forcing every set through a reps-and-weight presentation.

### Notes at three levels

Notes need stable, independently readable and writable homes:

1. **Session notes** — overall context, substitutions, energy, recovery, and session-wide events.
2. **Exercise-entry notes** — technique, pain, equipment, coaching cues, and why the exercise changed.
3. **Set notes** — exact performance context such as a painless tweak, failed or partial reps, range of motion, termination reason, or load convention.

Retrieval should preserve all three levels without concatenating away their scope. Amendments must not silently erase notes on untouched records.

### Idempotency, amendments, and stable IDs

- Submitting the same confirmed session again with the same idempotency key must return the original workout rather than create a duplicate.
- Retrying after a timeout or uncertain response must be safe.
- Amendments must update the existing workout by stable workout, entry, and set IDs.
- Adding late exercises or correcting a set must not create a second session.
- Unchanged entries, sets, notes, provenance, and timestamps should survive an amendment.
- Deleting a set or entry must be explicit, reviewable, and addressed by stable ID.
- Amendment idempotency needs the same deliberate retry testing as creation.

Observed on 30 November: workout `681` was amended successfully without duplication. Its workout ID and notes were preserved. Replacing grouped entries changed individual entry and set IDs. This exposes a V2 requirement: legacy set IDs and cross-version references need an explicit migration/redirect story rather than accidental identity loss.

### Explicit workout completion

“Save what we have”, “I’m finished”, and “the workout is complete” are distinct conversational states. V2 should represent at least planned, in progress, completed, and void, and require an explicit completion event.

Completion must remain amendable. If the athlete adds work after completion — especially the inevitable late dips — update the same workout, preserve its history, and record that completion was reopened or amended. Never invent a second workout solely because the first was already marked complete.

Acceptance scenario: the athlete confirms a completed session, then reports three late dip sets. Gym Ralph presents the exact amendment for confirmation; NextRep appends the dips to the original workout; the workout remains completed; the audit trail records the late addition; no duplicate session appears.

## Coaching context endpoint

Gym Ralph should be able to retrieve a compact, authoritative context bundle for the current coaching decision rather than reconstruct it from many unrelated calls. Candidate content:

- current programme, template, phase, and session intent;
- recent performances for planned exercises;
- athlete aliases and canonical IDs;
- active progression decisions and next-review dates;
- recent pain, recovery, and substitution notes;
- bodyweight trend and relevant body-composition context;
- recent steps/activity when it affects recovery;
- provenance and freshness for every imported signal;
- explicit gaps or uncertainty, never silently fabricated context.

The endpoint should be coaching-oriented without becoming a second source of truth. Stable IDs must link every summary back to its underlying records.

## Template and programme management

V2 should treat templates as editable plans, not immutable descriptions of what must happen:

- preserve the template/version used for a completed workout;
- allow substitutions, reordering, added exercises, omitted exercises, and equipment-driven changes;
- distinguish a one-off workout deviation from an intentional template update;
- let the athlete promote a successful deviation into the future template explicitly;
- expose canonical exercise IDs and set intent to agents;
- avoid rewriting historical sessions when a template changes;
- support preview, confirmation, and rollback/audit for template edits.

Open design question: should conversational coaches be allowed to propose template diffs directly, with the athlete approving the exact change in the same way workout writes are confirmed?

## Provenance and the unified daily timeline

Training, measurements, activity, and photos should appear together while retaining source-specific truth.

| Data | Likely source | Provenance requirements |
|---|---|---|
| Bodyweight/body composition | RENPHO import | Original timestamp, metric, unit, source/device, import time, raw value, transformations, duplicate key, and manual corrections. |
| Steps/activity | StepsApp import | Local date/time zone, steps, distance, active minutes, source, import/update time, and conflict rule when another source covers the same day. |
| Progress photos | iPhone/Shortcut or manual upload | Original capture time, journal date chosen, source, upload time, file identity/hash where appropriate, and whether the date was exact or user-corrected. |
| Workout data | Athlete, UI, legacy import, or Gym Ralph | Source, confirmation actor/time, idempotency key, stable IDs, amendments, and legacy mapping. |

Principles:

- Never overwrite raw imported evidence merely to make a cleaner timeline.
- Make manual corrections additive and auditable.
- Define deterministic deduplication and conflict rules per source.
- Record local time zone and distinguish measurement time from import time.
- Surface stale, partial, missing, and conflicting data to the coach.
- Keep photo provenance even if the displayed journal date differs from capture date.

## Training decision journal

Record not only what happened, but why a coaching or programming decision was made.

### Decision entry template

#### YYYY-MM-DD — Exercise or programme decision

- **Decision:** What changes or remains the same.
- **Evidence:** Performances, symptoms, recovery, phase, trend, and relevant history.
- **Interpretation:** The coaching reasoning, including uncertainty or competing explanations.
- **Alternatives considered:** Other credible choices and why they were not selected.
- **Next review:** Date, session, or measurable trigger.
- **Linked records:** Workout, exercise, set, template, and measurement IDs.
- **Author/provenance:** Athlete, Gym Ralph, another coach, or system rule.
- **Supersedes:** Earlier decision ID when applicable.

### Seed decision — 30 November 2026

- **Decision:** Maintain 26 kg on incline dumbbell bench press while reacclimatising to bulk volume.
- **Evidence:** First set reached 11 repetitions, matching strong pre-cut territory; the second set ended after a painless tweak.
- **Interpretation:** Performance supports the load, but immediate promotion would ignore the technique/sensation signal and the return to higher volume.
- **Alternatives considered:** Promote immediately; reduce load; omit further pressing.
- **Next review:** Next pressing session.
- **Linked exercise:** Incline dumbbell bench press (`1109`).
- **Provenance:** Gym Ralph coaching interpretation from the completed 30 November session; athlete confirmation still governs any programme change.

## Real-world acceptance suite

- **Alias safety:** An exact confirmed athlete alias resolves; an ambiguous phrase returns candidates and requires confirmation; no guess is persisted.
- **Identical consecutive grouping:** Only adjacent sets with matching meaningful fields collapse into a count.
- **Timed carry UI:** An 85-second farmer’s carry displays `1×85s`, never `1×0`.
- **Warm-up badge:** A warm-up remains visibly marked after save, retrieval, grouping, and amendment.
- **Bodyweight display:** A bodyweight dip displays `BW`; added weight and assistance remain distinct.
- **Three-level notes:** Session, exercise, and set notes round-trip independently and survive unrelated amendments.
- **Creation idempotency:** Repeated submission with one key yields one workout.
- **Amendment idempotency:** Repeated identical amendment yields one resulting change and no duplicate records.
- **Legacy IDs:** Imported or replaced legacy sets remain traceable through explicit mappings.
- **Late dips:** Exercises reported after completion amend the original completed workout after exact confirmation.
- **Template deviation:** A substitution affects one workout unless the athlete separately approves a template change.
- **Provenance:** RENPHO, StepsApp, photo, legacy, UI, and Gym Ralph records expose source and timestamps.
- **Decision history:** A superseded coaching decision remains readable with evidence and links.

## Product backlog seeded from field use

### High priority

- Native individual-set model with stable identity and presentation-layer grouping.
- Correct multidimensional set display for reps, duration, distance, bodyweight, assistance, and load conventions.
- First-class athlete aliases with explicit confirmation and audit metadata.
- Safe idempotent creation and amendment APIs with stable IDs.
- Three-level notes that round-trip without loss.
- Explicit, amendable workout completion and late-entry handling.

### Coaching and intelligence

- Coaching context endpoint.
- Training decision journal.
- Progression and promotion suggestions based on complete recent history.
- Exercise substitution support when equipment or recovery changes the plan.
- Personal records for load, repetitions, multi-set performance, duration, and distance.
- Automated weekly reviews that explain conclusions and cite underlying records.

### Platform and UX

- Template/version management with one-off deviations and explicit promotion to the plan.
- Unified daily timeline across training, body measurements, activity, recovery, nutrition, and photos.
- Provenance, freshness, conflicts, and correction history visible to athletes and agents.
- Legacy import mappings and identity-preserving migrations.

## Working protocol for future entries

Append dated observations under this section or extend the relevant topic above. Prefer evidence over aspiration. Include IDs when available, but never secrets, access tokens, or private image contents.

For each new finding, use:

```markdown
### YYYY-MM-DD — Short title

- **Observed:**
- **Expected:**
- **Impact:**
- **Evidence/IDs:**
- **V2 candidate:**
- **Acceptance test:**
- **Status:** Open / Accepted / Implemented / Rejected
```

### 2026-11-30 — The Late Dips Problem

- **Observation:** The athlete frequently declares a workout finished before performing additional dips.
- **V2 requirement:** Completed workouts must remain amendable without creating duplicate sessions.
- **Acceptance criteria:** Additional dips are appended to the original workout, with existing sets, notes and history preserved.
- **Design principle:** Workout completion should not prevent spontaneous additional training.
- **Athlete-specific observation:** Never assume he's finished until the fucking dips are done.

## Access and ownership

The repository copy is the canonical journal. The NextRep Gym Ralph connector currently exposes training, programme, exercise-resolution, measurement, activity, workout creation, and workout amendment tools, but it does **not** expose arbitrary repository-file read/write tools. Therefore Gym Ralph cannot independently append to this Markdown file through the NextRep connector alone.

Until a dedicated field-notes tool or repository connection is available:

1. Gym Ralph should surface a dated field note in the coaching conversation.
2. The athlete can ask Codex/Dev Ralph to reconcile it into this file.
3. The repository history remains the audit trail for edits.

Preferred V2 capability: a narrow append/read tool for this journal or, better, a structured field-note resource with Markdown export. It should support idempotency, author/provenance, timestamps, stable note IDs, and explicit links to workouts/exercises/sets without granting the coach unrestricted repository write access.

## Change log

- **2026-11-30:** Journal created and seeded from the first live Gym Ralph ↔ NextRep integration session.

<!-- nextrep-gym-ralph-field-note:676102b9-fd14-4005-94b4-a66e386c4a0f -->
### 2026-11-30 — Repository writes trigger Codex handoffs

- **Note ID:** `676102b9-fd14-4005-94b4-a66e386c4a0f`
- **Category:** integration-workflow
- **Observed:** Gym Ralph could read the field-notes journal, but direct repository writes triggered a Codex handoff.
- **Expected:** Gym Ralph can append a scoped field note directly from the existing coaching conversation.
- **Impact:** Product observations could not be captured in the coaching flow without changing tools.
- **Evidence/IDs:** Repository davidoliver1984/nextrep-unified; docs/GYM_RALPH_V2_FIELD_NOTES.md.
- **V2 candidate:** Use dedicated NextRep get_field_notes and append_field_note tools with constrained GitHub synchronisation.
- **Acceptance test:** Append returns a stable note ID and GitHub commit SHA; retrying the same idempotency key creates no duplicate; get_field_notes returns the canonical journal.
- **Status:** Implemented
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.

<!-- nextrep-gym-ralph-field-note:cc97b68f-b2f8-4dc7-8d87-e7d03404007a -->
### 2026-11-30 — The Mandatory Dips Problem — field test

- **Note ID:** `cc97b68f-b2f8-4dc7-8d87-e7d03404007a`
- **Category:** UX
- **Observed:** Athlete frequently adds upright dips after declaring a workout finished.
- **Expected:** Allow confirmed late additions to the same completed workout.
- **Impact:** Avoid duplicate workouts and missing training volume.
- **Evidence/IDs:** Workout 681 contains 12 slow upright dips; late additions are a recurring conversational pattern, not a verified post-save addition to workout 681.
- **V2 candidate:** Offer an add-to-completed-session workflow with explicit confirmation and an audit trail.
- **Acceptance test:** Append late dips to the original workout ID; preserve prior sets, notes and completed status; retry without duplicates.
- **Status:** Open
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.

<!-- nextrep-gym-ralph-field-note:a6680026-adbd-4f5e-a6d7-ed3408821057 -->
### 2026-12-01 — Prefer athlete aliases in athlete-facing UI

- **Note ID:** `a6680026-adbd-4f5e-a6d7-ed3408821057`
- **Category:** UX
- **Observed:** The progression interface displays the canonical catalogue name “Paul Carter Rear-Delt Fly” even though the athlete has explicitly confirmed and registered the personal alias “Chest-supported rear-delt fly”.
- **Expected:** Athlete-facing screens should prefer the athlete’s confirmed alias while retaining the canonical exercise identity underneath for data integrity, reporting, integrations and historical continuity.
- **Impact:** The current display exposes obscure catalogue terminology that the athlete does not use, making otherwise accurate progression data feel unfamiliar and reducing trust and readability.
- **Evidence/IDs:** Screenshot dated 2026-12-01 shows “Paul Carter Rear-Delt Fly”, 8kg → 12kg, +50%, across four logged sessions. Canonical exercise ID 2568; athlete alias ID 34; affected backfilled workouts 687 (2026-11-06), 693 (2026-11-12), 700 (2026-11-19), and 706 (2026-11-27).
- **V2 candidate:** Introduce athlete-aware exercise presentation. Resolve display labels in this order: confirmed athlete alias, preferred global display name, canonical catalogue name. Continue storing and linking the canonical exercise ID as the authoritative identity.
- **Acceptance test:** For athlete alias ID 34 mapped to exercise 2568, progression cards, workout history, templates and coaching views display “Chest-supported rear-delt fly”. API responses and stored records retain canonical exercise ID 2568. Removing or changing the alias updates future presentation without fragmenting history or creating a duplicate exercise.
- **Status:** Open
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.

<!-- nextrep-gym-ralph-field-note:937e5ed0-c85e-4a69-822e-e4c4ef5192a7 -->
### 2026-12-01 — Training templates need first-class duration prescriptions

- **Note ID:** `937e5ed0-c85e-4a69-822e-e4c4ef5192a7`
- **Category:** templates
- **Observed:** The current training-template write model requires every entry to contain sets, repetitions and weight, but provides no duration field. Timed work such as stationary bike, incline treadmill walking and Farmer's Walk must therefore encode minutes or seconds in the repetitions field and explain the real unit in notes.
- **Expected:** A template should prescribe an exercise using the measurement appropriate to that exercise, including duration in seconds or minutes, without misrepresenting time as repetitions. The athlete-facing workout should display the correct duration unit and the completed session should preserve it as structured data.
- **Impact:** Without structured duration support, template data is semantically incorrect, athlete-facing instructions are ambiguous, progression cannot be analysed reliably, and integrations must depend on free-text notes or conventions.
- **Evidence/IDs:** Great Reconstruction template design on 2026-12-01: Stationary bike (10 minutes), Treadmill (Incline) (15 minutes), and Farmer’s Walk (85 seconds) cannot be represented correctly by create_training_template, whose entry schema currently exposes only exercise_id, sets, repetitions, weight and notes.
- **V2 candidate:** Add first-class duration support to template entries and their generated workout sets. Consider a prescription model supporting repetitions, duration, distance and load as independent nullable fields, with exercise-aware validation and display. Timed entries should support units and sensible UI controls for seconds/minutes.
- **Acceptance test:** A template entry can prescribe timed cardio, loaded carries and timed holds using structured duration; duration is displayed with the correct unit in template and workout views; generated planned workouts retain the duration prescription; completed duration is stored and queryable without using the repetitions field or parsing notes; APIs and validation support duration alongside repetitions, load and distance.
- **Status:** Open
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.

<!-- nextrep-gym-ralph-field-note:d90f32bb-8c2b-42fc-86e3-f8cd0b52c66a -->
### 2026-12-01 — Calendar-based recurring template scheduling with effective dates

- **Note ID:** `d90f32bb-8c2b-42fc-86e3-f8cd0b52c66a`
- **Category:** planning
- **Observed:** Training templates can be created and edited, but there is no complete scheduling layer for assigning a template to recurring weekdays or date rules. The dashboard's 'Today’s workouts' area remains empty until a journal entry or workout is created manually, rather than surfacing the athlete's scheduled template automatically.
- **Expected:** An athlete should be able to assign templates to a calendar schedule, define recurrence and an effective-from date, optionally define an end date, and have the appropriate planned workout appear automatically in 'Today’s workouts' and future calendar views.
- **Impact:** Templates remain disconnected reference objects rather than an operational programme. The athlete must repeatedly create workouts manually, cannot preview or revise future training cleanly, and lacks a durable record of which programme version applied on a given date. This prevents NextRep from functioning as a complete planning and execution system.
- **Evidence/IDs:** Screenshot 2026-12-01 at 09.53.13 shows the dashboard card 'Today’s workouts — Your training planned for today' displaying 'Nothing planned yet' and requiring manual workout creation. Great Reconstruction requires six Monday–Saturday templates and would benefit from recurring calendar assignment.
- **V2 candidate:** Build a complete template and programme scheduling system: calendar assignment, weekday/recurrence rules, effective-from and optional effective-until dates, programme phases, exceptions and rescheduling, future-workout preview, and automatic materialisation or presentation of the scheduled template in 'Today’s workouts'. Preserve historical schedule versions when a programme changes.
- **Acceptance test:** A user can assign a template to one or more weekdays or recurrence rules; set effective-from and optional effective-until dates; preview scheduled workouts on a calendar; see the correct scheduled template automatically in 'Today’s workouts'; skip, move or substitute a single occurrence without corrupting the recurring rule; change a future schedule while preserving historical programme attribution; APIs expose schedules and resolved daily planned workouts.
- **Status:** Open
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.

<!-- nextrep-gym-ralph-field-note:4f79f1c1-1b6d-405e-a87f-6773413fbf40 -->
### 2026-12-01 — Canonical cross-platform MCP server for NextRep V2

- **Note ID:** `4f79f1c1-1b6d-405e-a87f-6773413fbf40`
- **Category:** MCP V2
- **Observed:** The current Gym Ralph integration successfully exposes NextRep training data and write operations to ChatGPT, but MCP schemas are represented in both the Laravel MCP server and the Site-hosted gateway. The surface is primarily tool-based, and the completed-session submission path has also been used to create planned sessions, demonstrating that generic record writes do not adequately represent the training lifecycle.
- **Expected:** NextRep V2 should expose one canonical, standards-based remote MCP server that can be used securely by ChatGPT, other compatible AI assistants, realtime voice agents, mobile or desktop applications, and automation clients. NextRep must remain the authoritative source of data and enforce domain rules regardless of which client initiates an operation.
- **Impact:** A canonical cross-platform server would prevent schema drift, reduce client-specific integration work, enable an ecosystem beyond Gym Ralph, and make planning, live workout logging, analysis and coaching consistent across AI products and NextRep applications. Explicit lifecycle operations would also prevent state errors such as planned exercises being marked complete.
- **Evidence/IDs:** Current endpoints include the Site-hosted Streamable HTTP MCP endpoint and Laravel /mcp/nextrep. Workout 709 exposed the planned-versus-completed lifecycle issue. Existing capabilities include workout history and amendments, canonical exercise resolution, programme and template management, measurements, activity and field notes.
- **V2 candidate:** Make Laravel the single canonical MCP implementation with per-user OAuth, granular scopes, shared validation and generated schemas. Model explicit operations for create_planned_workout, start_workout, record_workout_set, amend_set, complete_workout and void_workout. Keep prescribed and performed sets separate. Add MCP resources for athlete profile, current programme, workouts, exercise history, recovery and reports; preview-and-commit workflows for programme changes; server-calculated PBs, progression, volume and adherence; immutable audit events, optimistic locking and idempotency; realtime voice support; structured imports and long-running report/backfill tasks. Retain the ChatGPT Site as a thin gateway or user interface rather than a second source of tool definitions.
- **Acceptance test:** 1. A single versioned Laravel MCP manifest is authoritative. 2. The remote server is reachable over Streamable HTTP by multiple standards-compatible clients. 3. OAuth tokens are user-scoped with separate read, workout-write, programme-write, health and photo permissions. 4. Planned workouts begin incomplete and can transition only through explicit lifecycle operations. 5. Prescribed and performed sets are independently represented. 6. All writes use idempotency keys, record versions and audit events. 7. Programme changes support preview, confirmation and commit. 8. Stable resources expose athlete, programme, workout, exercise-history, recovery and report data. 9. ChatGPT, a second MCP client and a realtime voice client pass the same core read/write conformance tests. 10. Existing Gym Ralph workflows remain backwards compatible during migration.
- **Status:** Open
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.

<!-- nextrep-gym-ralph-field-note:3661649d-bf30-4d52-8c29-c05c7ef250eb -->
### 2026-12-05 — Future workout reminders and progression flags

- **Note ID:** `3661649d-bf30-4d52-8c29-c05c7ef250eb`
- **Category:** feature_request
- **Observed:** Training reminders agreed in chat (e.g. trial 37 kg V-bar pushdown Monday 7 Dec; review leg extension progression from 84 kg Saturday 12 Dec) are not exposed as date-linked reminders through the available Gym Ralph integration.
- **Expected:** Allow athlete or Gym Ralph to create a future reminder linked to a workout date, template and optionally exercise; display a visible flag beside that day and surface reminder when session is opened.
- **Impact:** Avoids losing progression intentions between sessions or context windows; supports fluid scheduling.
- **Evidence/IDs:** Programme 45, exercise 3015: trial 37 kg on 2026-12-07. Programme 50, exercise 2102: 2x12 at 84 kg on 2026-12-05; review next increment on next leg session, provisionally 2026-12-12.
- **V2 candidate:** Add persistent dated workout reminders with optional template/exercise linkage, pending/completed/dismissed state, rescheduling and API read/write support; surface flags on calendar and workout view.
- **Acceptance test:** Create reminder for future date; flag appears on that day and in session; reminder can follow rescheduled workout, be acknowledged or dismissed, and be retrieved by Gym Ralph; no automatic change to prescribed weight.
- **Status:** Open
- **Provenance:** Gym Ralph via the scoped NextRep field-notes tool.
