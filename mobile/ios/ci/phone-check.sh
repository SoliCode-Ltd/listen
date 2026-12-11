#!/bin/bash
# What a phone does with the app, tried in an iPhone simulator with the real app and the live
# site (AppUITests/PhoneCheckTests.swift): a long voice, started as the studio starts a made
# voice (by itself, seconds after a tap), keeps playing when the app is left and the phone is
# locked; the lock screen and Control Centre show Listen's player, whose Pause and Play reach the
# voice, also after a long pause (and, for comparison, Safari's first sound after the phone
# started); a notification opens the page it names; Save saves through the phone's own
# sheet and Share opens the share sheet; the Google and Apple sign-in buttons start the phone's
# own sign-in (closed again before anything is typed). As a visitor: nothing is signed in, no voice is made, nothing
# is paid. Keeps a video of the whole run and a picture of every step.
#   phone-check.sh <folder for the results>
# Run from mobile/ios/App, after the Xcode project is made and its packages fetched.
set -uo pipefail

OUT="$1"
mkdir -p "$OUT"
BUNDLE_ID="studio.listenai.app"
NAME="iPhone 17 Pro Max"
DEVICE="$(xcrun simctl list devices available | grep -F " $NAME (" | tail -1 | grep -oE '[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}' | head -1 || true)"
[ -n "$DEVICE" ] || { echo "::error::No $NAME simulator on this machine."; exit 1; }

xcrun simctl shutdown "$DEVICE" >/dev/null 2>&1 || true
xcrun simctl erase "$DEVICE"
xcrun simctl boot "$DEVICE"
xcrun simctl bootstatus "$DEVICE" -b >/dev/null
xcrun simctl ui "$DEVICE" appearance light

xcrun simctl io "$DEVICE" recordVideo --codec=h264 --force "$OUT/phone-check.mp4" >/dev/null 2>&1 &
RECORDER=$!
sleep 2

xcodebuild test \
  -project App.xcodeproj -scheme PhoneCheck \
  -destination "platform=iOS Simulator,id=$DEVICE" \
  -derivedDataPath "$RUNNER_TEMP/dd" \
  -clonedSourcePackagesDirPath "$RUNNER_TEMP/spm" \
  -resultBundlePath "$OUT/phone-check.xcresult" \
  LISTEN_APP_URL="${LISTEN_APP_URL:-https://listenai.studio}" \
  CODE_SIGNING_ALLOWED=NO 2>&1 | tee "$OUT/xcodebuild.log" | xcbeautify --renderer github-actions
TESTS=${PIPESTATUS[0]}

kill -INT "$RECORDER" 2>/dev/null || true
wait "$RECORDER" 2>/dev/null || true

# Every picture the steps took, by name.
mkdir -p "$OUT/pictures"
xcrun xcresulttool export attachments --path "$OUT/phone-check.xcresult" --output-path "$OUT/pictures" >/dev/null 2>&1 || true

LOG="$(cat "$(xcrun simctl get_app_container "$DEVICE" "$BUNDLE_ID" data 2>/dev/null)/Documents/listen-debug.log" 2>/dev/null || true)"
printf '%s\n' "$LOG" > "$OUT/app-record.txt"

echo "== What the app recorded =="
printf '%s\n' "$LOG" | grep -E "check |load |finished " | sed 's/^/  /' | tail -40

FAILED=0
result() { grep -E "Test [Cc]ase .*$1.* (passed|failed)" "$OUT/xcodebuild.log" | tail -1 | grep -qE ' passed' && echo yes || echo no; }
ran() { grep -qE "Test [Cc]ase .*$1.* (passed|failed)" "$OUT/xcodebuild.log" && echo yes || echo no; }
said() { grep -qF "$1" "$OUT/xcodebuild.log"; }

echo "== Results =="
# 1. The voice went on while the app was away: how far it got between leaving and coming back.
# Only the first test plays the check's sound, so its lines are the first ones that carry a time.
LEAVING="$(printf '%s\n' "$LOG" | grep -F 'check audio leaving {' | head -1 | grep -oE '"t":[0-9.]+' | cut -d: -f2)"
BACK_LINE="$(printf '%s\n' "$LOG" | grep -F 'check audio back {' | head -1)"
BACK="$(printf '%s\n' "$BACK_LINE" | grep -oE '"t":[0-9.]+' | cut -d: -f2)"
PAUSED_BACK="$(printf '%s\n' "$BACK_LINE" | grep -oE '"paused":(true|false)' | cut -d: -f2)"
if [ -n "$LEAVING" ] && [ -n "$BACK" ] && awk "BEGIN{exit !($BACK - $LEAVING >= 12)}"; then
  echo "  ok   the voice kept playing while the app was left and the phone locked (${LEAVING}s -> ${BACK}s, playing: $([ "$PAUSED_BACK" = false ] && echo yes || echo no))"
else
  echo "::error::The voice did not keep playing while the app was away (at ${LEAVING:-?}s when leaving, ${BACK:-?}s when back)."
  FAILED=1
fi
# 2 and 3. The lock screen's player and its buttons, from what the test saw ("PHONECHECK <variant>
# <stage>: <what>" lines in the test log). "studio" starts the voice as the studio starts a made
# voice (by itself, seconds after a tap); "safari" is Safari's first sound after the phone started,
# for comparison (information only).
# The lines are in the test log and, as attachments, among the exported files.
SAW="$( { cat "$OUT/xcodebuild.log"; for f in "$OUT"/pictures/*.txt; do [ -f "$f" ] && { cat "$f"; echo; }; done; } 2>/dev/null | grep -oE "PHONECHECK [a-z-]+ [^:]+: .*" | awk '!dup[$0]++')"
seen() { printf '%s\n' "$SAW" | grep -F "PHONECHECK $1 $2: $3" >/dev/null; }
if seen studio "lock screen" "the player, with the voice's title"; then
  echo "  ok   the lock screen showed Listen's player with the voice's title"
else echo "::error::The lock screen did not show Listen's player (see the pictures)."; FAILED=1; fi
if seen studio "after Pause and 3 s" "the player shows Play" && seen studio "after Play" "the player shows Pause"; then
  echo "  ok   Pause on the lock screen paused the voice and kept the player; Play started it again"
else echo "::error::Pause then Play on the lock screen did not both work (see the pictures)."; FAILED=1; fi
if seen studio-later "after Pause and 45 s" "the player shows Play" && seen studio-later "after Play" "the player shows Pause"; then
  echo "  ok   after 45 seconds paused, the player was still there and Play started the voice again"
else echo "::error::After 45 seconds paused, the lock screen's Play did not start the voice again (see the pictures)."; FAILED=1; fi
if seen studio "Control Centre" "the player, with the voice's title"; then
  echo "  ok   Control Centre showed Listen's player with the voice's title"
else echo "::error::Control Centre did not show Listen's player (see the pictures)."; FAILED=1; fi
echo "  (what the test saw at each step:)"
printf '%s\n' "$SAW" | sed 's/^PHONECHECK /       /'
echo "  (what the page told the app about its sound: $(printf '%s\n' "$LOG" | grep -F 'check page says playing:' | sed 's/^[0-9.]* check page says //' | tr '\n' ';' | sed 's/;$//'))"
# 4. A tapped notification opened the page it named.
if [ "$(result test2_NotificationOpens)" = yes ] && printf '%s\n' "$LOG" | grep -qE "(load|finished) https://[^ ]+/en/privacy-policy"; then
  echo "  ok   a tapped notification opened the page it named"
else echo "::error::A tapped notification did not open its page."; FAILED=1; fi
# 5 and 6. Save and Share opened the phone's own sheets.
SAVED="$(printf '%s\n' "$LOG" | grep -F 'check save ' | tail -1 | sed 's/^[0-9.]* check save //')"
if [ "$(result test3_SaveOpens)" = yes ] && printf '%s\n' "$SAVED" | grep -q '^saved '; then echo "  ok   Save opened the phone's save sheet and saved the file there (${SAVED})"
else echo "::error::Save did not open the phone's sheet and save the file (${SAVED:-the app wrote nothing})."; FAILED=1; fi
if [ "$(result test4_ShareOpens)" = yes ]; then echo "  ok   Share opened the phone's share sheet with the file"
else echo "::error::Share did not open the phone's sheet."; FAILED=1; fi

# 7 and 8. The sign-in buttons start the phone's own sign-in, and the app stays up.
if [ "$(result test5_GoogleSignIn)" = yes ]; then echo "  ok   Continue with Google: the phone asked, naming the app Listen, then showed Google's page in its sign-in sheet"
else echo "::error::Continue with Google did not go as it should (see the pictures)."; FAILED=1; fi
APPLE="$(printf '%s\n' "$LOG" | grep -F 'check apple sign-in' | tail -1 | sed 's/^[0-9.]* check //')"
if [ "$(result test6_AppleSignIn)" = yes ]; then echo "  ok   Continue with Apple started Apple's sign-in, and the app stayed up (${APPLE:-the app wrote nothing}; this simulator has no Apple ID to finish it)"
else echo "::error::Continue with Apple left the app unusable (${APPLE:-the app wrote nothing})."; FAILED=1; fi

xcrun simctl shutdown "$DEVICE" >/dev/null 2>&1 || true
[ "$TESTS" = 0 ] || echo "::warning::xcodebuild test ended with $TESTS (each result is above)."
exit "$FAILED"
