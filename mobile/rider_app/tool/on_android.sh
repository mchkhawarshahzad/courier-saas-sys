#!/usr/bin/env bash
# Runs integration_test on the connected emulator. Meanwhile it moves the phone and presses what belongs to the
# phone itself: its questions for permission, and the shutter of its camera.
set -uo pipefail
cd "$(dirname "$0")/.."

press() {
    local name window at said
    adb shell rm -f /sdcard/window.xml
    said=$(timeout 20 adb shell uiautomator dump /sdcard/window.xml 2>&1)
    window=$(adb shell cat /sdcard/window.xml 2>/dev/null | tr '>' '\n')
    if [ -z "$window" ]; then
        echo "The screen could not be read: $said"
        return 0
    fi
    for name in android:id/aerr_wait permission_allow_foreground_only_button permission_allow_button camera2:id/done_button camera2:id/confirm_button camera2:id/shutter_button; do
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

# A system app that is slow to start must not lay its message over the question of ours.
adb shell settings put global hide_error_dialogs 1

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
    adb shell dumpsys window | grep -E 'mCurrentFocus|mFocusedApp'
    adb logcat -d | grep -E 'ANR in|FATAL EXCEPTION|GrantPermissionsActivity|uiautomator' | tail -20
fi
exit "$result"
