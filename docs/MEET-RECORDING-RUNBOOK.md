# Google Meet recording runbook

This runbook covers Google Meet recordings for Delnavazan classrooms. Recordings are owned by the
organizer account (`classroom@delnavazan.com` by default), are written to that account's Google
Drive, and are verified by the platform. Delnavazan never starts a second recorder. The organizer
OAuth grant includes `https://www.googleapis.com/auth/drive` solely so the background retention
worker can rename, archive and delete the organizer's own recordings under the privacy and
integrity rules below; after deploying this change, reconnect Settings → Integrations → Google
Workspace once so the new scope is granted.

## Recording retention, naming and Mbox archive

The five-minute Google Meet worker runs `MeetRecordingRetentionService` after reconciliation:

- **Short recordings (< 5 minutes)** are removed from the organizer's Drive only after the artifact
  has ended, its duration is positively known to be under 300 seconds, its visibility is verified
  private with the organizer as the only permission, no legal hold is active, and the Drive owner
  and delete capability are confirmed. Every decision is written to the append-only processing
  events before the delete call; failures keep the original and retry with bounded backoff.
- **Processed lesson recordings (>= 5 minutes)** are named
  `Instrument – Term Number – Lesson Number` (for example `Piano – 1 – 3.mp4`) from the canonical
  instrument, term sequence and lesson sequence. Recordings without a complete canonical naming
  context are marked for review and left untouched.
- Meet spaces enable `artifactConfig.transcriptionConfig.autoTranscriptionGeneration` alongside
  recording, so Google generates transcripts. The worker retrieves them through the official Meet
  API (`conferenceRecords.transcripts` and transcript entries) within the existing Meet scopes.
- Relevant metadata, tags and a searchable index (instrument, term, lesson, course, duration,
  privacy, consent eligibility, research opt-in flag and transcript summary/text) are generated for
  future processing. Research eligibility remains opt-in and false by default.
- The processed video, transcript, metadata/index and a SHA-256 manifest are uploaded atomically to
  the mounted Mbox under the relevant instrument folder:
  `/mnt/mbox/DelnavazanRecordings/meet-recordings/<instrument>/term-<n>/lesson-<n>/<recording-uid>/`.
  The mount marker `/mnt/mbox/.delnavazan-mount` must exist; unavailable or read-only storage fails
  closed and the original Drive recording stays pending.
- **Upload integrity is verified twice** (byte length and SHA-256 against the source download and
  Drive metadata) and persisted in the append-only archive confirmation table before the original
  Drive file is deleted. A failed verification, privacy/permission change, concurrent rename or
  legal hold leaves the original untouched. After verified deletion, authorised playback streams
  from the Mbox copy through the same access decision and range-safe media headers.
- **Consent-first containment (2026-12-24):** approved Academy policy requires affirmative and
  verifiable consent, withdrawal before/during class and fail-closed behavior when consent cannot be
  verified. The Meet API can configure `autoRecordingGeneration`/`autoTranscriptionGeneration` and
  read generated artifacts, but it has no verified method to stop an in-progress recording without
  ending the entire conference. Automated Meet recording and transcription are therefore disabled
  (both set to `OFF`) on every provisioned and converged classroom until compliant provider controls
  are verified; normal lesson delivery and classroom access are unchanged.
- Consent-first recording choices remain separate: recording requires an explicit current Student or
  guardian `allow` (and Teacher mandatory terms/recording consent); withdrawal appends a `decline`,
  stops/quarantines retained recordings and blocks playback/new capture; research
  (`research_model_training`) stays a separate opt-in and withdrawal. Student/Teacher/guardian
  playback requires ownership, live current consent, recording disposition and verified-private
  privacy/playback; guardians require an active guardian-representative authority grant bound to
  the exact dependent Student; grants/tickets are bounded (playback grant 120s maximum, gateway
  ticket 60s default capped at grant expiry). Administrators see metadata only; compliance access
  requires a capability and documented reason. Pipeline failures and transcript delays raise
  administrator alerts and never widen access.

## How recording is configured

- Provisioning and convergence set the Meet space's `artifactConfig.recordingConfig.autoRecordingGeneration`
  and `artifactConfig.transcriptionConfig.autoTranscriptionGeneration` to `OFF` for every class,
  including introductory bookings and test sessions, until consent-first withdrawal controls are
  provider-verified. The capture eligibility helper reports
  `recording_provider_not_consent_enforced`; the worker converges existing/upcoming spaces to `OFF`
  and withdrawal immediately converges a subject's active spaces to `OFF`.
- Google only auto-starts a recording when *someone with the privilege to record joins the meeting
  on web* and the space's `autoRecordingGeneration` is `ON`. It is deliberately `OFF` under the
  current containment.
- Recording depends on the organizer account, not the Teacher: the Workspace edition must support
  recording, the Workspace admin must allow recording for Meet, and the organizer's Drive must be
  enabled with free quota. Operator read-only verification of provider-side Meet recording settings
  remains required alongside the diagnostic `meet_operational.recording_configuration` report.

## Symptom → cause checklist

| Symptom | Most likely cause | Verification |
|---|---|---|
| Recording never starts (no spinner) | Expected under consent-first containment: `autoRecordingGeneration` is OFF; also failed config PATCH, Teacher joined on mobile, admin disabled recording, unsupported Workspace edition | Check the classroom row `recording_state=disabled` and `meet_operational.recording_configuration` in the release diagnostic; do not enable capture until compliant withdrawal controls are verified |
| Recording spins for a few minutes, then "recording stopped" / nothing saved | **The host or co-host did not join on web.** Google only initialises auto-recording when the organizer or the COHOST Teacher joins from a computer browser; a Teacher on the mobile app or a phone produces exactly this spinner-then-stop. Drive quota, Drive write policy and admin recording settings are secondary causes | Meet quality tool → open the meeting → **Recording status**. It reports **"Failed to initialise"** when no web host/co-host was present. Check the participant device icons in the same view: a phone icon next to the Teacher's email confirms it |
| Short recording file exists but the class continued | Recording was cut short mid-call (for example Drive quota or a policy stop) | The platform raises the `recording_ended_early` alert (`recording_stopped_while_participants_remained`) |
| No recording file at all after class | Recording never started, or stopped before any file persisted | The platform raises the `recording_missing` alert after the 2-hour processing grace |

Note the July 2026 Google change: the "Meet Recordings" folder is now "Legacy Meet Recordings"
inside a new "Google Meet" folder with per-meeting sub-folders. Old links keep working.

## Confirmed production case (21 November 2026)

Two introductory classes (17 and 20 November 2026) failed exactly this way. The organizer account
had **300 GB free and 0 bytes used**, Business Standard was assigned, the Meet recording policy and
participant consent were both ON, and the space config was `autoRecordingGeneration: ON`. The Meet
quality tool showed **`Recording status: Failed to initialise`** for the calls, and the Teacher
co-host (`nimasepandar@gmail.com`, a verified COHOST space member) had joined from a **phone** in
every affected meeting while the organizer was not in the call. The recording never initialised.
Conclusion: this is a join-device requirement, not a Delnavazan configuration fault. The pre-class
page now tells the Teacher this explicitly.

## Mobile devices (Android and iPhone)

Google's device rules differ, and the platform has no API to override them:

| Device | Automatic recording | Manual recording by the COHOST Teacher |
|---|---|---|
| Computer web browser | Starts automatically when the host/co-host joins | Works |
| Android Meet app | **Never starts automatically** — Google requires a host/co-host on web | **Works**: Teacher opens the meeting menu (⋮) → Recording → Start recording and keeps the app open |
| iPhone / iPad | Never starts automatically | **Not supported at all** — Google only allows recording on a computer or Android device |

Operational guidance:

- **Android Teachers**: start the recording manually at the beginning of class; it is saved to the
  organizer's Drive exactly like an automatic recording, and the platform reconciles and alerts the
  same way.
- **iPhone Teachers**: recording is not possible from the device. For a class that must be recorded,
  the Teacher joins from a computer browser, or Delnavazan arranges an Android device or a computer
  for that class.
- Turning moderation off does not "unlock" mobile recording: out-of-domain participants cannot
  record in non-moderated meetings, so it makes mobile recording worse, not better. (Moderation is
  off for a different reason — see *Waiting room and join policy* below.)

## Automated organizer companion (Raspberry Pi)

Recording no longer depends on the Teacher's device. An operator-owned Raspberry Pi keeps a signed-in
`classroom@delnavazan.com` browser profile and joins the class as the organizer **on web** when the
Teacher presses the portal **Start class** button. That organizer web join is what satisfies Google's
auto-recording requirement; the Teacher stays a co-host on any device.

- Platform side: the Teacher join action enqueues one coalesced companion request for that classroom
  (a Student join never triggers it), the queue holds only the classroom identity, and the Meet URI
  is unsealed at claim time and never stored. Token-protected endpoints under
  `/wp-json/delnavazan-platform/v1/meet/recorder/` serve the companion; an empty
  `dzn_meet_recorder_token` option disables them.
- Device side: `tools/pi/meet-recorder/` holds the agent, its systemd unit and its runbook. The agent
  drives the organizer profile over the **loopback** DevTools protocol (port 9222, never exposed),
  clicks Join, confirms the in-call UI, and reports the result. It then holds the door — clicking
  **Admit** whenever Meet shows a participant waiting — until the recording indicator appears (a
  short `DZN_LEAVE_GRACE`, default 8 s, then it leaves; never longer than 40 s by default), both
  participants are inside with nobody waiting, or the `DZN_ADMIT_HOLD_SECONDS` cap (150 s) is
  reached. Google keeps recording while the Teacher and Student remain.
  It arrives for every class, including one whose Student declined recording, because a space can
  need a host to open the door. Under current consent-first containment recording remains OFF; the
  companion only mirrors the gate entry and the organizer is the only account that can let anyone
  in. A classroom #110 incident showed exactly that: a healthy, schedule-matched space, four portal
  links and zero participant sessions, until the organizer entered by hand.
  Leaving promptly is deliberate: a third participant makes Meet tile the call, so the Teacher and
  Student see each other in a smaller frame for as long as the organizer stays.
- Governance exception: browser automation is forbidden **inside the platform plugin** for the Meet
  integration, because a portal join must stay a pure redirect and never a scraping dependency. The
  companion lives outside the plugin on the operator's own hardware, is best-effort, and holds no
  production write access beyond that single signed-in organizer session. If it fails or is offline,
  the Teacher and Student still join, and the platform's `recording_missing` /
  `recording_ended_early` reconciliation still reports the gap.
- The unverified residual risk is Google's Terms of Use for automated interaction with Meet; the
  owner accepted it explicitly for this single organizer account.


## Audio quality: Studio sound and noise cancellation

Google ties Studio sound to noise cancellation: *"Google Workspace with Gemini users: Studio sound
replaces noise cancellation"*, and *"Studio sound is automatically active for dial-in and web when
noise cancellation is enabled."* Noise cancellation is **on by default** on Business Standard, so
every eligible meeting starts with AI audio processing that is tuned for speech, not instruments.

What can and cannot be done about it:

- **There is no organisation-wide switch.** The Meet service pages in the Admin console (Meet video
  settings, Meet safety settings, Gemini settings) have no noise-cancellation or Studio sound policy
  on this edition, and Google's Meet Help documents only the per-user toggle. Do not promise an
  admin-side fix.
- **There is no API switch either.** Verified against the live discovery document on 2026-11-25
  (`https://meet.googleapis.com/$discovery/rest?version=v2`, revision `20261117`): the `SpaceConfig`
  schema exposes only `accessType`, `moderation`, `moderationRestrictions`, `entryPointAccess`,
  `artifactConfig` (recording, smart notes, transcription) and `attendanceReportGenerationType`.
  There is no audio, noise-cancellation or Studio sound field, so
  `GoogleWorkspaceClassroomService` cannot set it when it patches
  `config.accessType,config.moderation,config.artifactConfig.recordingConfig.autoRecordingGeneration`.
- **It is per account *and* per device/browser.** Meet remembers the choice for one account on one
  device. A new laptop, a new browser profile or a switched Google account brings Studio sound back
  on. This is the most common reason an operator believes "we turned it off and it came back".
- **What the platform does instead:** the classroom page renders a prominent pre-join sound-check
  card for both roles (`theme/template-parts/classroom/meet.php`, class
  `dzn-meet-entry__sound-check`) that says the academy cannot switch it off remotely and gives the
  three steps. Keep that card: it is the only moment the participant can act before the class.
- **Per account** (survives for that Google account): Meet → **Settings → Audio** → turn **Studio
  sound** / **Noise cancellation** off. It can be done before joining (More options → Settings →
  Audio) or mid-call. Google's own guidance: *"If you need other sounds in your meeting, like music,
  turn off noise cancellation."*
- **Who it affects the recording:** each participant's processed microphone audio is what reaches
  the meeting mix, so it is the **Teacher's** account that matters. The organizer companion joins
  from the Pi with no microphone (`Mic not found`), so its setting never changes a recording.
- **Teachers on personal Google accounts** are outside any Workspace policy, so this stays a
  one-time device setting for them; the pre-class page should keep telling them to do it.

## Recording layout

- A viewer can stop the active-speaker switching in their own window: **More options → Change
  layout → Tiled**. Meet remembers the layout per device/account.
- The **cloud recording** is composited server-side and follows the active speaker plus any shared
  content. There is no admin, space or API setting for a tiled/side-by-side recording, so a
  participant's layout choice never changes the file.
- If a fixed grid is a hard requirement, the only route is a client-side capture of a Tiled window
  (for example the Pi recording its own browser window and system audio) instead of Google's
  recorder — a different pipeline, not a Meet setting.

## Owner-side verification (Google admin)

1. **Drive storage** — open Drive as the organizer account (`classroom@delnavazan.com`) and check
   the storage page (Settings → Storage). Recordings shorter than five minutes are removed by the
   retention policy, and processed recordings move to Mbox before the Drive original is deleted;
   if the retention alerts show failures, check the Mbox mount and Drive permission scope first.
   Check the organization storage quota in
   the Workspace Admin console (Storage) as well: a full organization quota blocks recordings even
   when the personal quota has room.
2. **Workspace edition** — recording requires Business Standard/Plus, Enterprise, Essentials,
   Teaching and Learning Upgrade, Workspace Individual, or a 2 TB+ Google One plan. Business Starter
   does not include recording.
3. **Admin console** — Apps → Google Workspace → Google Meet → Meet video settings: confirm
   "Let users record their meetings" is ON for the organizer's organizational unit, and that the
   organizer's Drive is not disabled.
4. **Meet quality tool** — Apps → Google Workspace → Google Meet → Meet quality tool → open the
   meeting: `Recording status` should read `Recording` (or a completed recording). `Failed to
   initialise` means no host/co-host was in the call on web. The participant rows show device icons;
   a phone icon next to the Teacher confirms the cause.
5. **In-meeting evidence** — the Meet UI message at the moment of failure names the cause
   ("Not enough storage space", admin policy, etc.). Ask the Teacher to screenshot it.

## What the platform reports

- The five-minute classroom worker reconciles ended classrooms (lessons **and** introductory
  bookings since #740) against the official `conferenceRecords → recordings` API and verifies each
  MP4's metadata, permissions and readability.
- Alerts land in `meet_recording_alerts`, fire `dzn_meet_recording_alert`, and email the WordPress
  admin address: `recording_missing`, `recording_ended_without_artifact`, `recording_did_not_end`,
  `recording_unplayable`, `recording_privacy_*`, and `recording_ended_early` (raised post-hoc with
  detail `recording_stopped_while_participants_remained` when the recording ended at least five
  minutes before the last participant left).
- The recording health report is visible under Settings → Integrations (Google Meet classroom).
- A truncated recording remains playable and verified; the artifact row is marked with
  `failure_reason_code = recording_ended_early` so the evidence trail distinguishes it.

## Google emails that cannot be disabled

Calendar invitation, update, cancellation and reminder emails for Delnavazan events are suppressed
by the platform (`sendUpdates=none` and `reminders.useDefault=false`). Google still sends a "your
recording is ready" email to the meeting organizer and to the person who started the recording when
a recording completes; that email is a Meet product behaviour and cannot be disabled through the
API.

## Waiting room and join policy

Every space is created with **moderation OFF** (`GoogleWorkspaceClassroomRule::moderation()`), so a
participant joins the room directly instead of waiting for somebody to admit them. That matters
because the companion is the only organizer: with a waiting room, a class whose co-host had not
arrived yet could strand everyone behind an admit button that nobody could press. The Meet link is
obtainable only through the authenticated portal (`DZN_MEET_CALENDAR_ATTENDEES` off, attendees
detached), so the portal is the boundary, not the waiting room.

- `config.accessType` stays `OPEN` so the organizer's absence is supported; set
  `DZN_MEET_ACCESS_TYPE` to `TRUSTED`/`RESTRICTED` to tighten it.
- To restore the waiting room, define `DZN_MEET_SPACE_MODERATION` as `ON` in `wp-config.php`. New and
  re-provisioned spaces pick it up immediately, and the five-minute worker converges booking spaces
  at most hourly (audit `space_access_converged`). A rescheduled class re-asserts the policy in the
  same request, so a lesson moved to "today" never inherits a waiting room.
- Consequence to accept knowingly: anyone who has the Meet link can join without approval.

**A join never degrades to the Calendar space.** Once the organizer is configured, pressing "Join"
resolves the Delnavazan-owned space, and if that classroom is missing, still on an older schedule
version or waiting on its co-host assignment, the join path repairs it inline
(`MeetClassroomJoinService::resolveForLesson()`) and then fails closed with "the classroom is not
ready yet" (*کلاس هنوز آماده نشده است*) plus one `meet_classroom_not_ready_at_join` /
`meet_classroom_missing_at_join` operator alert. Serving the raw Calendar event instead would drop
the Teacher or Student into Google's own waiting room, where only a human signed in as
`classroom@delnavazan.com` can admit them. If that alert appears, check the alert row's detail (the
provider exception), then `wp dzn-meet retry_classroom`, and as a last resort have the organizer join
the meeting and admit the participant by hand.

**The space policy is proved, not assumed.** `accessType`, `moderation` and the entry point are
patched together (`entryPointAccess=ALL` unless the operator pins it), and the space is then read
back: a seat answering 200 is not proof that Google applied the policy, and a Workspace administrator
can still gate entry. When the read-back still reports a gated space the classroom is recorded as
`space_access_gated`, and the Join path raises `meet_space_gated_at_join` with the effective policy
instead of pretending the room is open. A build that rejects `entryPointAccess` falls back to the two
stable fields and records `entry_point_access_unsupported`, so the read-back still decides.

**The link's space must be the space the verdict was proved for.** The classroom row (`space_name`)
and its active sealed reference can drift apart when a space replacement half-fails: the new
reference is sealed active, the configuration PATCH and the COHOST member never land, and
`cohost_state` still says `verified` from the older space. The participant then receives a link into
a fresh space with `moderation ON` and no members, so everybody — including the Teacher — waits
behind "the host will let you in", and no recording starts because `autoRecordingGeneration` is still
`OFF`. This is the confirmed 3 December 2026 case (classrooms 82 and 84, alerts
`meet_calendar_conference_mismatch`). Three invariants prevent it: the active reference is read
deterministically (`ORDER BY id DESC`), `MeetCoHostRule::spaceMatches()` binds a ready verdict to one
space, and `ensureForLesson()` re-provisions a classroom whose row and reference disagree. The join
path refuses such a classroom (`classroom_space_mismatch`), repairs it inline and keeps the same link,
so the row is re-patched to `moderation OFF`/recording `OFF` and the Teacher is re-created and verified
as COHOST on the space the link actually opens.

**The door is proved at Join, not remembered.** `MeetClassroomJoinService::openForLesson()` asks
`GoogleWorkspaceClassroomService::proveDoor()` before serving the link: the effective policy read-back
plus the live `spaces.members.list` COHOST check for the Teacher's current email. A gated space with a
verified COHOST behind the door is served; a gated space with nobody behind it is repaired (membership
re-created and verified, audit `cohost_restored_at_join`) before the link is served, and
`meet_space_door_unheld` alerts the operator. A provider read that fails is unknown, never a gate: an
unreadable space must not refuse a class. `MeetRecorderQueue::requestForLessonId()` is called from
that single resolution point for both roles, so the organizer companion is requested no matter which
participant pressed Join first.

## Attendance auto-confirmation

The owner policy since v3 (`canonical_attendance_presence_v3`) is **presence, not identity**: a class
settles as delivered when **at least two participants other than the organizer/liaison are
simultaneously present for 1200 seconds (20 minutes)** inside `[start − 30 min, end + 30 min)`.

- **Who** a participant is does not matter. A signed-in account, a personal Gmail account and a guest
  all count as one person; two devices of the same account are unioned, never double-counted. A
  verified identity mapping only labels the role and is no longer a precondition.
- **When** matters. The 20 minutes must fall inside the class window: 30 minutes before the scheduled
  start through 30 minutes after the scheduled end. An open link the day before, the day after, or at
  any other date never qualifies. The threshold is contiguous: a gap splits the run (1199 s fails).
- **The liaison is excluded.** The recording companion joins as the single Delnavazan organizer. On
  its first recorded class the platform binds the organizer's Meet account from the companion's
  `recorder_join` event (nearest signed-in arrival inside the same 180 s tolerance, 30 s distinct
  margin) and stores it once as a `liaison` mapping. That account is never counted. Until the binding
  succeeds, the class defers to manual review instead of risking a two-person false positive.
  A Teacher or Student account is never eligible for this binding; if an earlier run bound one, the
  binding is revoked automatically (`attendance_liaison_revoked`) and re-learned on the next
  reconciliation, because excluding a participant can make the two-person threshold unreachable.
- **Repeated observations add evidence.** Each Meet session is polled more than once — first while it
  is still open, then again after it ends. Every distinct `(account, join, leave)` reading is ingested
  as its own evidence row and the assessment unions them, so a class that was still in progress at the
  first poll still settles once the leave instant is known.
- **A stall is visible.** An unprovisioned provider-evidence actor, an unattributable organizer, and a
  rejected intake each raise one deduplicated alert per classroom (Settings → Integrations and
  `wp dzn-meet status`), instead of leaving the session row silently deferred.
- **Everything else is manual.** One participant, a short overlap, an open interval (no leave time), a
  cancelled class, a conflicting recorded outcome or a closed Term produce an
  anomaly/review case and never auto-settle. Teacher or Student reports to the administrator follow
  the existing reviewed-outcome path.
- **Activation.** The rule applies to occurrences beginning at or after the recorded cutover policy.
  Record the next prospective cutover once per rule change:
  `wp dzn-meet attendance_cutover --at="<UTC a few minutes ahead>" --user=<administrator_id>`.
  A class that started earlier keeps the rule it was admitted under; the retired
  `canonical_attendance_overlap_v2` (verified Teacher ∩ Student, one hour of grace either side) stays
  readable for those cases.
- **One-time portal claims still help.** They attribute roles for the portals and summaries, but they
  are no longer required for attendance.

### Introductory classes: delivered by default after ten minutes

An introduction is not held open waiting for attendance. The owner policy is that an introductory
class which has ended **is delivered by default**, so the continuation payment link is never delayed
by an integration stall.

- **Deadline.** Ten minutes after the scheduled end (`ends_at_utc + 600 s`), the
  `dzn_intro_completion_deadline` worker evaluates the classroom.
- **Evidence first.** The worker asks the durable Meet participant evidence whether the class really
  happened. When two participants other than the organizer were present for the threshold, the
  outcome is recorded as provider-delivered with the attendance evidence attached.
- **Default otherwise.** When the evidence does not qualify — no conference record, an unresolved
  liaison, an unconfigured provider actor, one participant, a short overlap — the introduction is
  still completed automatically (`source = automatic_completion`) and the payment link goes out. The
  audit event is `intro_attendance.default_completed`, with the assessment state and anomalies.
- **A mistake costs nothing.** If a class was completed although the Student and Teacher did not
  meet, open the booking case in the Enrolment workspace and use **Re-organize this introduction**.
  It opens the ordinary intro dialog with the same Student, course and Teacher; that command creates
  no payment, so the replacement class is free. The original outcome and its history stay intact.
- **Stalled continuation is visible.** If the automatic completion is recorded but the continuation
  invitation cannot be prepared (for example the Teacher is no longer available), the classroom
  raises the `intro_preparation_stalled` Meet alert instead of failing silently. Retry it from the
  Enrolment workspace.

## Term classes: completed by default, Teacher confirms

The same owner policy applies to the weekly lessons inside a Term, with one difference: a Term
lesson is completed by default as soon as the automated worker reaches it after the scheduled end,
even when the Google Meet evidence never proved two-person presence.

- **Missing evidence does not hold the class back.** An `open` or `ready_for_review` attendance case
  is an absence of proof, not a contradiction, so it no longer blocks the presumed completion. The
  only state that still blocks is `settlement_pending`, because canonical authority is being written
  for that case at that moment. A **conflicting** report still blocks until it is settled, closed
  without change or adjudicated.
- **The presumption never charges.** It is a lifecycle fact only
  (`canonical_lesson_presumed_completed`), so Finance keeps the lesson in
  `presumed_completion_review` (pending, blocking) instead of paying it.
- **The Teacher finishes the job.** Inside the seven-day manual window the Teacher Portal still shows
  the delivery confirmation for a presumed lesson, and it now accepts the ordinary Google Meet
  failures — fewer than two participants observed (`participants_below_two`), presence under the
  1200 s threshold (`presence_below_threshold`) and a session whose leave instant never arrived
  (`open_interval`). Confirming records verified delivery and captures Finance through the normal
  completion-proof seam.
- **Contradictions stay with the administrator.** An impossible or invalid interval, late evidence,
  a duplicate event, a mismatched identity or a canonical truth conflict is never resolved by a
  Teacher confirmation; it remains in the attendance review queue.
