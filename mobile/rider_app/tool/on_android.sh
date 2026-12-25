#!/usr/bin/env bash
# Runs integration_test on the connected emulator. Meanwhile it moves the phone and presses what belongs to the
# phone itself: its questions for permission, and the shutter of its camera.
set -uo pipefail
cd "$(dirname "$0")/.."

press() {
    local name window at
    adb shell uiautomator dump /sdcard/window.xml >/dev/null 2>&1 || return 0
    window=$(adb shell cat /sdcard/window.xml | tr '>' '\n')
    for name in permission_allow_foreground_only_button permission_allow_button camera2:id/done_button camera2:id/confirm_button camera2:id/shutter_button; do
        at=$(grep "$name\"" <<<"$window" | grep 'enabled="true"' | sed -n 's/.*bounds="\[\([0-9]*\),\([0-9]*\)\]\[\([0-9]*\),\([0-9]*\)\]".*/\1 \2 \3 \4/p' | head -1)
        if [ -n "$at" ]; then
            echo "Pressed $name"
            # shellcheck disable=SC2086
            set -- $at
            adb shell input tap $((($1 + $3) / 2)) $((($2 + $4) / 2))
            return 0
        fi
    done
}

(
    for i in $(seq 1 600); do
        adb emu geo fix "74.35$((i % 90 + 10))" 31.52 >/dev/null 2>&1
        press
        sleep 1
    done
) &
finger=$!
flutter test integration_test --no-pub
result=$?
kill "$finger"
if [ "$result" -ne 0 ]; then
    adb exec-out screencap -p > build/last-screen.png
    adb logcat -d -t 1500 > build/last-log.txt
fi
exit "$result"
