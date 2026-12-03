# Meet recording companion (Raspberry Pi)

The companion is an operator-owned device that joins a class as the **organizer** (`classroom@`)
on web. Google only starts `autoRecordingGeneration` when a host/co-host joins on web, so this
device triggers the recording for every class regardless of the teacher's phone/browser. The class
never depends on it: if the companion is offline or fails, the teacher and student still join and
teach, and the platform's recording reconciliation raises the missing-recording alert.

## Flow

1. A Teacher presses the portal **Start class / Join** button (the only entry to a class). The join
   controller enqueues one **companion join** for that classroom (coalesced; a rejoin creates a new
   request after the previous one completed). A Student joining never triggers the companion: there
   is nothing worth recording before the teacher is there.
2. The platform keeps the request in the `dzn_meet_recorder_jobs` option (classroom id only; the
   Meet URI is resolved from the sealed vault on claim and never stored in the option).
3. This agent polls `GET /wp-json/delnavazan-platform/v1/meet/recorder/next` with its bearer token,
   receives the join URI, opens it in the signed-in `chromium-classroom` profile over the
   loopback DevTools protocol (CDP), clicks **Join**, waits for the in-call UI, reports `joined`,
   and then holds the door: it clicks **Admit** whenever Meet shows a participant waiting, and it
   leaves on the first of three events — the recording indicator, both participants inside with
   nobody waiting, or the hold cap `DZN_ADMIT_HOLD_SECONDS` (150 s by default).
4. The door is why it arrives for **every** class, including one whose Student declined recording:
   an organizer-created space can gate entry, and the organizer is the only account that can let
   anyone in. Google keeps recording while the teacher/student remain, so once the room is filled
   the organizer's presence is not needed either.
5. Leaving is prompt on purpose. The agent polls every 2 s, stays a short grace
   (`DZN_LEAVE_GRACE`, default 8 s) after the recording indicator appears, and normally leaves
   within ~20 s of joining. It never stays longer than `min(DZN_LEAVE_AFTER,
   DZN_RECORDING_CONFIRM_TIMEOUT)` (40 s by default) once recording is confirmed, and it reports
   which branch happened (`recorder_left_call_after_recording_confirmed`,
   `recorder_left_call_after_participants_joined` or `recorder_left_call_recording_unconfirmed`).
   This matters for layout: a third participant makes Meet tile the call, so the Teacher and
   Student see each other smaller for as long as the organizer is present.
6. One companion joins one class at a time: while it is in a call it is not polling, so a second
   class that starts during that short stay is picked up when the stay ends.

## Why the companion is not in the call

A job that never reaches the in-call UI used to report a single `recorder_call_not_started`, which
could mean three very different things. The agent now classifies the entry page and reports the
cause, so the classroom audit row says what actually happened:

| Detail | Meaning | Action |
|---|---|---|
| `recorder_organizer_signed_out` | The `chromium-classroom` profile is not signed in as the organizer — Meet showed a Google sign-in/account screen | Sign the Pi's Chromium in as `classroom@delnavazan.com`; the companion cannot open any door without it |
| `recorder_door_held` | Google held the **organizer** at the waiting room (`DZN_DOOR_WAIT`, 20 s) | A Workspace policy is gating the space: check Meet safety settings / Quick access for the organizer's OU |
| `recorder_call_not_started` | No join button and no sign-in screen appeared within `DZN_JOIN_TIMEOUT` | Usually a cold browser or a slow meeting page; check the journal line, which now prints the page title and URL |
| `recorder_page_not_loaded` | The tab never left `about:blank`, so the join URL was never requested | A browser fault, not a slow meeting: restart the Chromium companion (`classroom-browser.sh`) and check the `chromium-classroom` profile for a crash on startup |

A signed-in organizer never knocks: if it does, the space or the tenant policy is the cause, not the
agent. Each attempt logs the page title and URL when it gives up, so the journal is readable without
attaching to the browser.

## One-time installation

On the Pi as `hamed`:

```sh
# 1. Python environment for the agent
python3 -m venv ~/.local/share/meet-recorder/venv
~/.local/share/meet-recorder/venv/bin/pip install websocket-client

# 2. Agent and service
install -d ~/bin
install -m 0755 meet-recorder-agent.py ~/bin/meet-recorder-agent.py
sudo install -m 0644 dzn-meet-recorder.service /etc/systemd/system/dzn-meet-recorder.service

# 3. Secret configuration (root-owned, never committed)
sudo install -m 0600 dzn-meet-recorder.env.example /etc/dzn-meet-recorder.env
sudoedit /etc/dzn-meet-recorder.env   # set DZN_RECORDER_TOKEN
sudo systemctl daemon-reload
sudo systemctl enable --now dzn-meet-recorder.service
```

On the WordPress host, set the same token once:

```sh
wp option update dzn_meet_recorder_token "$(openssl rand -hex 32)"
```

The token is a secret: never commit it, never print it, and keep the env file root-owned `0600`.
An empty token disables the recorder endpoints (HTTP 503).

## Organizer browser profile

The companion profile is signed into `classroom@delnavazan.com` and is kept alive by
`classroom-browser.sh`, which launches Chromium with CDP on loopback only. Install it and let the
script own the launch:

```sh
install -m 0755 classroom-browser.sh ~/bin/classroom-browser.sh
```

The flags it keeps alive (do not add others — a different `--password-store` invalidates the
profile's cookies):

```sh
chromium --ozone-platform=wayland \
  --user-data-dir=/home/hamed/.config/chromium-classroom \
  --password-store=basic \
  --remote-debugging-port=9222 --remote-allow-origins=* \
  --no-first-run --disable-sync about:blank
```

`--password-store=basic` is load-bearing, not cosmetic. When the browser is started from SSH, cron
or a service it is outside the graphical session, so `gnome-keyring` cannot be unlocked; Chromium
then waits on the keyring unlock prompt and **every navigation hangs** — the tab stays on
`about:blank` while `data:` URLs still render, which looks exactly like a slow or broken meeting
(observed 3 December 2026: `Page.navigate` never replied and the recorder reported
`recorder_page_not_loaded`). The basic store removes the keyring from the join path entirely.

The cost is one manual step: changing the password store makes previously keyring-encrypted cookies
unreadable, so after installing this script (and after any keyring change) sign the profile in to
Google once as `classroom@delnavazan.com`. The browser keeps that session across restarts from then
on. A `recorder_organizer_signed_out` row in the classroom event log means this sign-in is missing.

Start it from the graphical session so it restarts after a crash or a reboot — on the Raspberry Pi
that is one line in `~/.config/labwc/autostart`:

```sh
/home/hamed/bin/classroom-browser.sh >/dev/null 2>&1 &
```

CDP listens on `127.0.0.1` only; do not expose port 9222.

## Verification

```sh
# The agent polls and logs to the journal
journalctl -u dzn-meet-recorder -f

# The platform audit trail records each companion join
wp eval 'global $wpdb; foreach ($wpdb->get_results("SELECT classroom_id,result_state,reason_code,created_at FROM {$wpdb->prefix}dzn_meet_classroom_events WHERE operation=\"recorder_join\" ORDER BY id DESC LIMIT 10") as $row) echo json_encode($row),"\n";'

# Google's quality tool must show "Recording" for the class (not "Failed to initialise")
```

## Failure behavior

- The agent, platform queue, or organizer profile can fail independently; none blocks a class.
- A pending request older than 15 minutes is discarded; a claimed request whose agent vanished is
  reclaimable after 10 minutes.
- Only classrooms whose `recording_state` is `configured` are enqueued, so a Student opt-out never
  joins the companion.
- The agent never logs the bearer token or the Meet URI.
