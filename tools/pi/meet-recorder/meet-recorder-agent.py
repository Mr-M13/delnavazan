#!/usr/bin/env python3
"""Delnavazan Meet recording companion.

Polls the platform for a pending classroom join, opens that class in the signed-in organizer
Chromium profile over the loopback DevTools protocol, clicks Join, admits anyone the space holds at
the door, and leaves again as soon as it is no longer needed. The class itself never depends on this
agent: if it is down or fails, the teacher/student still join and the platform reports the missing
recording.

Two jobs, one presence. The organizer is the only account that can open a Meet space that gates
entry, and joining on web is what starts auto-recording. So the agent leaves on whichever comes
first: the recording indicator appeared, or both participants are inside and nobody is waiting.
If the class does not record — the Student declined consent, for example — the agent still arrives,
because the door does not care whether a recording is expected.

Leaving quickly is a quality requirement, not just tidiness: while the organizer is in the call,
Meet tiles a three-person layout, so the Teacher and Student see each other in a smaller frame.
Google keeps recording after the organizer leaves as long as the Teacher and Student remain, so
the companion only needs to be present until the recording starts and the room fills.

Configuration (environment, normally /etc/dzn-meet-recorder.env):
  DZN_BASE_URL                 https://delnavazan.com
  DZN_RECORDER_TOKEN           shared bearer token set by the platform operator
  DZN_CDP_URL                  http://127.0.0.1:9222
  DZN_POLL_SECONDS             5
  DZN_JOIN_TIMEOUT             75
  DZN_LEAVE_AFTER              40    minimum stay while the room fills
  DZN_RECORDING_CONFIRM_TIMEOUT 40   seconds to wait for the recording indicator
  DZN_ADMIT_HOLD_SECONDS       150   hard cap while holding the door open
  DZN_LEAVE_GRACE              8     seconds to stay after the exit condition appears
"""

from __future__ import annotations

import json
import os
import sys
import time
import traceback
import urllib.error
import urllib.request
from urllib.parse import urlparse

try:
    import websocket  # websocket-client
except ImportError:  # pragma: no cover - surfaced at startup
    print("meet-recorder: python package websocket-client is required", file=sys.stderr)
    raise SystemExit(2)

BASE_URL = os.environ.get("DZN_BASE_URL", "https://delnavazan.com").rstrip("/")
TOKEN = os.environ.get("DZN_RECORDER_TOKEN", "").strip()
CDP_URL = os.environ.get("DZN_CDP_URL", "http://127.0.0.1:9222").rstrip("/")
POLL_SECONDS = max(2, int(os.environ.get("DZN_POLL_SECONDS", "5")))
JOIN_TIMEOUT = max(10, int(os.environ.get("DZN_JOIN_TIMEOUT", "75")))
# A signed-in organizer should never be held at the door. When it happens it is a policy answer, and
# waiting the whole join timeout on it only delays the report, so the door gets its own short wait.
DOOR_WAIT = max(5, int(os.environ.get("DZN_DOOR_WAIT", "20")))
RETRY_CLICK_AFTER = 10
# The call is left as soon as the recording indicator is visible, so these are ceilings rather
# than a fixed stay. Thirty seconds is the floor for a cold Meet boot; the grace covers the moment
# between the indicator appearing and Google's recorder actually attaching to the conference.
LEAVE_AFTER = max(15, int(os.environ.get("DZN_LEAVE_AFTER", "40")))
RECORDING_CONFIRM_TIMEOUT = max(15, int(os.environ.get("DZN_RECORDING_CONFIRM_TIMEOUT", str(LEAVE_AFTER))))
ADMIT_HOLD_SECONDS = max(30, int(os.environ.get("DZN_ADMIT_HOLD_SECONDS", "150")))
LEAVE_GRACE = max(0, int(os.environ.get("DZN_LEAVE_GRACE", "8")))
STAY_LIMIT = min(LEAVE_AFTER, RECORDING_CONFIRM_TIMEOUT)
# The doorway hold is longer than the recording hold: a late Student would otherwise arrive at a
# space that has nobody left who can open it.
HOLD_LIMIT = max(STAY_LIMIT, ADMIT_HOLD_SECONDS)
RECORDING_POLL_SECONDS = 2
API = f"{BASE_URL}/wp-json/delnavazan-platform/v1/meet/recorder"
NEXT_URL = f"{BASE_URL}/wp-json/delnavazan-platform/v1/meet/recorder/next"
RESULT_URL = f"{BASE_URL}/wp-json/delnavazan-platform/v1/meet/recorder/result"


MEET_HOST = "meet.google.com"


def is_meet_url(value: str) -> bool:
    """True only for a bare https://meet.google.com/<code> URL."""
    try:
        parts = urlparse(value)
        host = (parts.hostname or "").lower()
    except ValueError:
        return False
    return (
        parts.scheme == "https"
        and host == MEET_HOST
        and not parts.username
        and not parts.password
        and parts.path.strip("/") != ""
    )


def log(message: str) -> None:
    print(f"meet-recorder: {message}", file=sys.stderr, flush=True)


def http_json(url: str, method: str = "GET", payload: dict | None = None, timeout: int = 20) -> dict:
    data = None
    headers = {
        "Authorization": f"Bearer {TOKEN}",
        "Accept": "application/json",
        "User-Agent": "Delnavazan-Meet-Recorder/1.0",
    }
    if payload is not None:
        data = json.dumps(payload).encode("utf-8")
        headers["Content-Type"] = "application/json"
    request = urllib.request.Request(url, data=data, headers=headers, method=method)
    with urllib.request.urlopen(request, timeout=timeout) as response:
        body = response.read().decode("utf-8", "replace")
    return json.loads(body) if body.strip() else {}


def cdp_get(path: str) -> dict:
    with urllib.request.urlopen(f"{CDP_URL}{path}", timeout=10) as response:
        return json.loads(response.read().decode("utf-8", "replace"))


def browser_socket() -> str:
    version = cdp_get("/json/version")
    socket_url = str(version.get("webSocketDebuggerUrl", ""))
    if not socket_url:
        raise RuntimeError("cdp_browser_socket_missing")
    return socket_url


def page_socket_for(target_id: str, timeout: int = 20) -> str:
    """Resolve the DevTools socket of the tab we just created, never another tab."""
    deadline = time.time() + timeout
    while time.time() < deadline:
        for target in cdp_get("/json"):
            if target.get("type") != "page":
                continue
            socket_url = str(target.get("webSocketDebuggerUrl", ""))
            if not socket_url:
                continue
            if target_id and str(target.get("id", "")) == target_id:
                return socket_url
        time.sleep(0.5)
    for target in cdp_get("/json"):
        if target.get("type") == "page" and is_meet_url(str(target.get("url", ""))):
            socket_url = str(target.get("webSocketDebuggerUrl", ""))
            if socket_url:
                return socket_url
    raise RuntimeError("cdp_page_socket_missing")


def close_stale_meet_tabs() -> None:
    """A crash can leave the organizer joined in an orphan tab; start from one clean state."""
    try:
        targets = cdp_get("/json")
    except Exception:
        return
    stale = [
        str(target.get("id", ""))
        for target in targets
        if target.get("type") == "page" and is_meet_url(str(target.get("url", "")))
    ]
    if not stale:
        return
    control = Cdp(browser_socket())
    try:
        for target_id in stale:
            control.call("Target.closeTarget", {"targetId": target_id})
        log(f"closed {len(stale)} stale Meet tab(s)")
    finally:
        control.close()


class Cdp:
    def __init__(self, socket_url: str) -> None:
        self.ws = websocket.create_connection(socket_url, timeout=15)
        self.next_id = 0
        self.session_id = ""

    def call(self, method: str, params: dict | None = None) -> dict:
        self.next_id += 1
        identifier = self.next_id
        frame = {"id": identifier, "method": method, "params": params or {}}
        if self.session_id:
            frame["sessionId"] = self.session_id
        self.ws.send(json.dumps(frame))
        while True:
            try:
                message = json.loads(self.ws.recv())
            except Exception as error:
                # The journal must name the command that went unanswered, not only the socket.
                raise type(error)(f"{method} got no reply: {error}") from error
            if int(message.get("id", 0)) == identifier:
                return message

    def send(self, method: str, params: dict | None = None) -> None:
        """Send a command that has no usable reply.

        `Page.navigate` answers on a socket that Chromium may detach during the cross-process
        navigation, so waiting for the reply can block until the socket times out even though the
        page loaded. The caller polls the page instead of trusting the response.
        """
        self.next_id += 1
        frame = {"id": self.next_id, "method": method, "params": params or {}}
        if self.session_id:
            frame["sessionId"] = self.session_id
        self.ws.send(json.dumps(frame))

    def evaluate(self, expression: str) -> str:
        result = self.call("Runtime.evaluate", {"expression": expression, "returnByValue": True})
        value = result.get("result", {}).get("result", {}).get("value")
        return str(value) if value is not None else ""

    def close(self) -> None:
        try:
            self.ws.close()
        except Exception:
            pass


class Page(Cdp):
    """One classroom tab, driven through a flattened session on the browser socket.

    A per-tab socket is detached when the tab navigates into another renderer process, which is what
    happens on the first Meet load; every `Runtime.evaluate` after that timed out even though the
    page was alive. `Target.attachToTarget` keeps the session bound to the target itself, so the
    same socket keeps answering across the navigation.
    """

    def __init__(self, target_id: str) -> None:
        super().__init__(browser_socket())
        self.target_id = target_id
        reply = self.call("Target.attachToTarget", {"targetId": target_id, "flatten": True})
        self.session_id = str(reply.get("result", {}).get("sessionId", ""))
        if not self.session_id:
            raise RuntimeError("cdp_attach_failed")


JOIN_JS = """(() => {
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  const match = buttons.find((b) => {
    const text = ((b.textContent || '') + ' ' + (b.getAttribute('aria-label') || '')).toLowerCase();
    return text.includes('join the call') || text.includes('join now') || text.includes('ask to join');
  });
  if (!match) return 'notfound';
  match.click();
  return 'clicked';
})()"""

IN_CALL_JS = """(() => {
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  return buttons.some((b) => {
    const text = ((b.textContent || '') + ' ' + (b.getAttribute('aria-label') || '')).toLowerCase();
    return text.includes('leave call') || text.includes('leave the call');
  }) ? 'incall' : 'waiting';
})()"""

# The entry screen is the only place that tells the truth about why the companion is not in the
# call. A signed-out organizer profile, a knock at the door and a page that never rendered all look
# like "no in-call UI" to IN_CALL_JS, so they used to collapse into one useless reason code. This
# classifies the page instead, so the platform records an actionable cause.
PAGE_STATE_JS = """(() => {
  const norm = (value) => (value || '').trim().toLowerCase();
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  const labels = buttons.map((b) => norm(b.textContent) + ' ' + norm(b.getAttribute('aria-label')));
  if (labels.some((t) => t.includes('leave call') || t.includes('leave the call'))) return 'incall';
  if ((location.hostname || '').includes('accounts.google.com')) return 'signed_out';
  const text = norm(document.body ? document.body.innerText : '').slice(0, 6000);
  if (text.includes('choose an account') || text.includes('use another account')
      || text.includes('sign in to continue')) return 'signed_out';
  if (text.includes('waiting for the host') || text.includes('waiting for a host')
      || text.includes('let you in') || text.includes('asking to be let in')
      || text.includes('be able to join') || text.includes('waiting room')) return 'knock';
  if (labels.some((t) => t.includes('join now') || t.includes('join the call') || t.includes('ask to join'))) return 'prejoin';
  return 'unknown';
})()"""

ENTRY_PAGE_JS = """(() => document.title + ' :: ' + location.href)()"""

# Meet marks an active recording with a labelled control in the call chrome and a banner at the top
# of the stage. Both signals are read; the top-of-stage text scan is bounded to the upper area so a
# chat message that merely says "recording" cannot be mistaken for the indicator.
RECORDING_JS = """(() => {
  const norm = (value) => (value || '').trim().toLowerCase();
  for (const el of document.querySelectorAll('[aria-label], [data-tooltip]')) {
    const label = norm(el.getAttribute('aria-label') || el.getAttribute('data-tooltip'));
    if (label === 'recording' || label === 'stop recording' || label.startsWith('recording ')) return 'recording';
  }
  const limit = window.innerHeight * 0.3;
  for (const el of document.querySelectorAll('span, div')) {
    if (el.children.length) continue;
    const text = norm(el.textContent);
    if (!text || text.length > 80) continue;
    if (!text.includes('recording') && !text.includes('being recorded')) continue;
    const rect = el.getBoundingClientRect();
    if (rect.width > 0 && rect.height > 0 && rect.top >= 0 && rect.top < limit) return 'recording';
  }
  return 'waiting';
})()"""

LEAVE_JS = """(() => {
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  const match = buttons.find((b) => {
    const text = ((b.textContent || '') + ' ' + (b.getAttribute('aria-label') || '')).toLowerCase();
    return text.includes('leave call') || text.includes('leave the call');
  });
  if (!match) return 'notfound';
  match.click();
  return 'clicked';
})()"""

# How many people are inside, and how many are still held at the door. Meet tags an in-call tile
# with data-participant-id and a waiting participant with data-requested-participant-id, so the
# agent can tell "the room is full" apart from "somebody is stuck behind the door".
PARTICIPANTS_JS = """(() => {
  const joined = document.querySelectorAll('[data-participant-id]').length;
  const waiting = document.querySelectorAll('[data-requested-participant-id]').length;
  return joined + ':' + waiting;
})()"""

# Presenting the organizer is normally enough to open the space. Some Workspace policies still hold
# a participant behind an admit control, so a visible one is clicked as a fallback.
ADMIT_JS = """(() => {
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  const match = buttons.find((b) => {
    const text = ((b.textContent || '') + ' ' + (b.getAttribute('aria-label') || '')).trim().toLowerCase();
    return text === 'admit' || text === 'admit all' || text === 'let them in' || text === 'let in'
      || text === 'admit them' || text.startsWith('admit ');
  });
  if (!match) return 'none';
  match.click();
  return 'clicked';
})()"""

CONFIRM_LEAVE_JS = """(() => {
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  const match = buttons.find((b) => (b.textContent || '').trim() === 'Just leave the call');
  if (!match) return 'none';
  match.click();
  return 'left';
})()"""

# Meet shows "no camera/microphone" and "join anyway" prompts on a headless Raspberry Pi.
DISMISS_JS = """(() => {
  const exact = ['ok', 'got it', 'dismiss', 'join anyway'];
  const phrases = ['continue without', 'without a microphone', 'without a camera'];
  const buttons = [...document.querySelectorAll('button, [role="button"]')];
  let clicked = 0;
  for (const b of buttons) {
    const text = (b.textContent || '').trim().toLowerCase();
    if (!text.length || text.length > 40) continue;
    if (exact.includes(text) || phrases.some((w) => text.includes(w))) {
      b.click();
      clicked += 1;
    }
  }
  return clicked;
})()"""


def open_target(join_uri: str) -> tuple[str, "Page"]:
    """Open the classroom tab and start loading the meeting.

    `Target.createTarget` with a URL leaves the tab on `about:blank` on this Chromium build, and the
    per-tab debugger socket dies when the tab navigates into another renderer process — that is why
    every command after navigation timed out. The tab is created blank, a flattened session is
    attached to the browser socket (which survives navigation), navigation is requested without
    waiting for its reply, and the caller polls the page state as the only proof that the meeting
    loaded.
    """
    control = Cdp(browser_socket())
    try:
        created = control.call("Target.createTarget", {"url": "about:blank"})
        target_id = str(created.get("result", {}).get("targetId", ""))
        if not target_id:
            raise RuntimeError("cdp_target_create_failed")
    finally:
        control.close()
    page = Page(target_id)
    page.send("Page.navigate", {"url": join_uri})
    return target_id, page


def join_call(page: Cdp) -> tuple[str, str]:
    """Click Join when it appears and report why the companion is not in the call.

    Returns `(state, detail)`. `joined` means the in-call UI is up. `signed_out` means the organizer
    Chromium profile is not signed in as the account that owns the space — the companion can never
    open the door in that state, so it must be surfaced instead of retried. `door` means Google is
    holding the organizer at the waiting room, which is a host-policy problem, not a missing call.
    """
    deadline = time.time() + JOIN_TIMEOUT
    clicks = 0
    clicked_at = 0.0
    state = "unknown"
    knock_deadline = 0.0
    loaded = False
    while time.time() < deadline:
        try:
            state = page.evaluate(PAGE_STATE_JS).strip() or "unknown"
            if not loaded:
                href = page.evaluate("location.href")
                if href and not href.startswith("about:"):
                    loaded = True
                    log(f"opened {href}")
            if state == "incall":
                return "joined", "recorder_in_call"
            if state == "signed_out":
                log("organizer profile is signed out of Google")
                return "signed_out", "recorder_organizer_signed_out"
            if state == "knock":
                # The organizer is the space's owner; a knock means a policy is holding it. Give
                # Google a moment to let the owner through, then report the door instead of
                # spending the whole join timeout on a screen that will not change by itself.
                if knock_deadline == 0.0:
                    knock_deadline = time.time() + DOOR_WAIT
                    log("organizer is held at the door by Google")
                elif time.time() >= knock_deadline:
                    return "door", "recorder_door_held"
            page.evaluate(DISMISS_JS)
            if state == "prejoin" and (clicks == 0 or time.time() - clicked_at > RETRY_CLICK_AFTER):
                if page.evaluate(JOIN_JS) == "clicked":
                    clicks += 1
                    clicked_at = time.time()
                    log(f"clicked join ({clicks})")
        except Exception:
            pass
        time.sleep(1.0)
    if not loaded:
        # A tab that never left about:blank is a browser fault, not a slow meeting: the join URL was
        # never requested at all and retrying the same tab cannot help.
        return "blank", "recorder_page_not_loaded"
    return "timeout", "recorder_call_not_started"


def grace_then_leave(deadline: float, started: float) -> int:
    """Stay a short moment after the exit condition so the change settles, then report the stay."""
    grace_deadline = min(deadline, time.time() + LEAVE_GRACE)
    while time.time() < grace_deadline:
        time.sleep(0.5)
    return int(time.time() - started)


def wait_for_exit(page: Cdp) -> tuple[str, int]:
    """Hold the door only as long as it is needed, then return which condition ended the stay.

    Branches: `confirmed` (Google shows the recording indicator), `participants` (both the Teacher
    and the Student are inside and nobody is waiting) or `unconfirmed` (the hold cap was reached).
    """
    started = time.time()
    deadline = started + HOLD_LIMIT
    while time.time() < deadline:
        try:
            if page.evaluate(ADMIT_JS) == "clicked":
                log("admitted a waiting participant")
            if page.evaluate(RECORDING_JS) == "recording":
                return "confirmed", grace_then_leave(deadline, started)
            counts = str(page.evaluate(PARTICIPANTS_JS) or "").split(":")
            joined = int(counts[0]) if counts and counts[0].strip().isdigit() else 0
            waiting = int(counts[1]) if len(counts) > 1 and counts[1].strip().isdigit() else 0
            # The organizer is one of the joined participants, so Teacher + Student means three.
            if joined >= 3 and waiting == 0:
                return "participants", grace_then_leave(deadline, started)
        except Exception:
            pass
        time.sleep(RECORDING_POLL_SECONDS)
    return "unconfirmed", int(time.time() - started)


def leave_call(page: Cdp) -> None:
    try:
        page.evaluate(LEAVE_JS)
    except Exception:
        return
    time.sleep(2.0)
    try:
        page.evaluate(CONFIRM_LEAVE_JS)
    except Exception:
        pass


def close_target(target_id: str) -> None:
    try:
        control = Cdp(browser_socket())
        control.call("Target.closeTarget", {"targetId": target_id})
        control.close()
    except Exception:
        pass


def report(job: dict, state: str, detail: str) -> None:
    payload = {
        "uid": str(job.get("uid", "")),
        "classroom_id": int(job.get("classroom_id", 0)),
        "state": state,
        "detail": detail[:200],
    }
    deadline = time.time() + 60
    while time.time() < deadline:
        try:
            http_json(RESULT_URL, "POST", payload)
            return
        except Exception as error:  # retry a transient platform failure
            log(f"result report retry: {type(error).__name__}")
            time.sleep(5)
    log("result report failed")


def process(job: dict) -> None:
    classroom_id = int(job.get("classroom_id", 0))
    join_uri = str(job.get("join_uri", ""))
    if classroom_id < 1 or not is_meet_url(join_uri):
        report(job, "failed", "recorder_job_invalid")
        return
    target_id = ""
    try:
        close_stale_meet_tabs()
        target_id, page = open_target(join_uri)
        try:
            state, detail = join_call(page)
            if state != "joined":
                log(f"classroom {classroom_id} not entered: {state} ({detail}) at {page.evaluate(ENTRY_PAGE_JS)}")
                report(job, "failed", detail)
                return
            log(f"joined classroom {classroom_id}; holding the door until the room is filled")
            report(job, "joined", "recorder_in_call")
            outcome, stayed = wait_for_exit(page)
            leave_call(page)
            log(f"left classroom {classroom_id} after {stayed}s ({outcome})")
            # Both details keep the historical `recorder_left_call` prefix the platform and the
            # source contract already rely on, and add which branch actually ended the stay.
            if outcome == "confirmed":
                report(job, "left", f"recorder_left_call_after_recording_confirmed;{stayed}s")
            elif outcome == "participants":
                report(job, "left", f"recorder_left_call_after_participants_joined;{stayed}s")
            else:
                report(job, "left", f"recorder_left_call_recording_unconfirmed;{stayed}s")
        finally:
            page.close()
    except Exception as error:
        log(f"classroom {classroom_id} failed: {type(error).__name__}: {error}")
        log(traceback.format_exc().strip().replace("\n", " | "))
        report(job, "failed", f"recorder_agent_{type(error).__name__}")
    finally:
        if target_id:
            close_target(target_id)


def main() -> None:
    if not TOKEN:
        log("DZN_RECORDER_TOKEN is not configured; agent disabled")
        raise SystemExit(2)
    close_stale_meet_tabs()
    log(f"polling {NEXT_URL} every {POLL_SECONDS}s")
    while True:
        try:
            response = http_json(NEXT_URL)
            job = response.get("job")
            if isinstance(job, dict) and job:
                process(job)
            else:
                time.sleep(POLL_SECONDS)
        except urllib.error.HTTPError as error:
            log(f"platform HTTP {error.code}; backing off")
            time.sleep(max(POLL_SECONDS, 30))
        except Exception as error:
            log(f"poll failed: {type(error).__name__}")
            time.sleep(POLL_SECONDS)


if __name__ == "__main__":
    main()
