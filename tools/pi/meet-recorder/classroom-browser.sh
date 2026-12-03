#!/bin/sh
# Keep the organizer Chromium profile alive with loopback DevTools for the recorder companion.
#
# The companion agent (meet-recorder-agent.py) drives this browser over 127.0.0.1:9222. Nothing is
# exposed off the device: no host forwarding, no firewall exception. See README.md in this folder.
#
# Rendering flags are deliberate. On the Pi's Wayland stack the Debian defaults
# (--enable-gpu-rasterization / --use-angle=gles) wedged the renderer on meet.google.com: the tab
# loaded but every Runtime.evaluate hung until the socket timed out. Software rendering plus the
# anti-freeze flags keeps a background meeting tab responsive, and --use-fake-ui-for-media-stream
# removes the camera/microphone permission bubble that otherwise blocks the join.
#
# --password-store=basic is also deliberate. This browser is started from SSH/systemd, outside the
# desktop session, so gnome-keyring cannot be unlocked and Chromium blocks on its unlock prompt:
# every navigation then hangs with the tab stuck on about:blank. A dedicated appliance profile
# avoids the keyring entirely. Switching stores makes keyring-encrypted cookies unreadable, so the
# profile must be signed in to Google once after this change (and after any keyring change).
set -eu

PROFILE="${DZN_CLASSROOM_PROFILE:-$HOME/.config/chromium-classroom}"
PORT="${DZN_CDP_PORT:-9222}"
START_URL="${1:-about:blank}"

while :; do
    if curl -sf --max-time 2 "http://127.0.0.1:$PORT/json/version" >/dev/null 2>&1; then
        sleep 10
        continue
    fi
    chromium \
        --ozone-platform=wayland \
        --user-data-dir="$PROFILE" \
        --password-store=basic \
        --remote-debugging-port="$PORT" \
        --remote-allow-origins='*' \
        --no-first-run \
        --no-default-browser-check \
        --disable-sync \
        --disable-gpu \
        --disable-gpu-rasterization \
        --use-gl=swiftshader \
        --use-fake-ui-for-media-stream \
        --autoplay-policy=no-user-gesture-required \
        --disable-background-timer-throttling \
        --disable-renderer-backgrounding \
        --disable-backgrounding-occluded-windows \
        --disable-features=CalculateNativeWinOcclusion,MediaRouter \
        "$START_URL" || true
    sleep 5
done
