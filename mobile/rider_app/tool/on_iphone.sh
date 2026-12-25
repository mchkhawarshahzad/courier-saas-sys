#!/usr/bin/env bash
# Runs integration_test on an iPhone simulator (needs a Mac). The permission for the location is given and the
# phone is moved from here, because these belong to the phone and not to the app.
set -uo pipefail
cd "$(dirname "$0")/.."

phone=$(xcrun simctl list devices available | grep -E '^ +iPhone' | head -1 | grep -oE '[0-9A-F-]{36}')
xcrun simctl boot "$phone"
xcrun simctl bootstatus "$phone"

(
    for i in $(seq 1 1500); do
        xcrun simctl privacy "$phone" grant location com.couriersaas.riderApp >/dev/null 2>&1
        xcrun simctl location "$phone" set "31.52,74.35$((i % 90 + 10))" >/dev/null 2>&1
        sleep 2
    done
) &
finger=$!
flutter test integration_test --no-pub -d "$phone"
result=$?
kill "$finger"
exit "$result"
