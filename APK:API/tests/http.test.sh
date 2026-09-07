# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
set -u
B=http://127.0.0.1:8080
K='X-Api-Key: test-api-key'
pass=0; fail=0
t() { # name expected_status actual_status extra
  if [ "$2" = "$3" ]; then pass=$((pass+1)); echo "  ok   $1"; 
  else fail=$((fail+1)); echo "  FAIL $1 (want $2 got $3) $4"; fi
}
code() { curl -s -o /tmp/body -w '%{http_code}' "$@"; }

echo "gate"
t "health needs no key"      200 "$(code $B/health)"
t "a route without a key 401" 401 "$(code $B/bus/now)"
t "a wrong key 401"           401 "$(code -H 'X-Api-Key: nope' $B/bus/now)"
t "the right key passes"      200 "$(code -H "$K" $B/bus/now)"
t "an unknown route 404"      404 "$(code -H "$K" $B/bus/nothing)"
t "preflight 204"             204 "$(code -X OPTIONS -H 'Origin: https://apk.audio' $B/bus/now)"

echo "install"
t "install rejects the api key" 403 "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{"install_key":"test-api-key"}' $B/install)"
t "install accepts its own key" 200 "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{"install_key":"test-install-key"}' $B/install)"

echo "session + deltas"
S=0190a1b2-c3d4-7e5f-8a9b-000000000001
t "open a session" 200 "$(code -X POST -H "$K" -H 'Content-Type: application/json' \
  -d "{\"guid\":\"$S\",\"listener\":\"http-test\",\"broker_host\":\"127.0.0.1\"}" $B/bus/sessions)"
t "heartbeat"      200 "$(code -X POST -H "$K" -d '{}' $B/bus/sessions/$S/heartbeat)"
t "deltas need a known session" 409 "$(code -X POST -H "$K" -H 'Content-Type: application/json' \
  -d '{"session":"0190a1b2-c3d4-7e5f-8a9b-0000000000ff","deltas":[]}' $B/bus/deltas)"

BODY='{"session":"'$S'","topics":[
 {"guid":"0190a1b2-c3d4-7e5f-8a9b-000000000010","path":"HTTP"},
 {"guid":"0190a1b2-c3d4-7e5f-8a9b-000000000011","path":"HTTP/meter","parent_guid":"0190a1b2-c3d4-7e5f-8a9b-000000000010","is_leaf":true}],
 "deltas":[{"guid":"0190a1b2-c3d4-7e5f-8a9b-000000000020","topic":"HTTP/meter","value":"-18.5"}]}'
t "write a delta" 200 "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d "$BODY" $B/bus/deltas)"
echo "       -> $(cat /tmp/body)"

DUP='{"session":"'$S'","deltas":[{"guid":"0190a1b2-c3d4-7e5f-8a9b-000000000021","topic":"HTTP/meter","value":"-18.5"}]}'
code -X POST -H "$K" -H 'Content-Type: application/json' -d "$DUP" $B/bus/deltas >/dev/null
echo "       republish -> $(cat /tmp/body)"
grep -q '"written":0' /tmp/body && { pass=$((pass+1)); echo "  ok   an identical republish writes no row"; } || { fail=$((fail+1)); echo "  FAIL identical republish wrote a row"; }

t "an undeclared topic 409" 409 "$(code -X POST -H "$K" -H 'Content-Type: application/json' \
  -d '{"session":"'$S'","deltas":[{"guid":"0190a1b2-c3d4-7e5f-8a9b-000000000022","topic":"HTTP/ghost","value":"1"}]}' $B/bus/deltas)"
t "a bad guid 400" 400 "$(code -X POST -H "$K" -H 'Content-Type: application/json' \
  -d '{"session":"'$S'","deltas":[{"guid":"nope","topic":"HTTP/meter","value":"9"}]}' $B/bus/deltas)"

echo "reads"
code -H "$K" "$B/bus/now" >/dev/null; echo "       now -> $(cat /tmp/body)"
grep -q '"number":-18.5' /tmp/body && { pass=$((pass+1)); echo "  ok   bus_now parses the numeric fast path"; } || { fail=$((fail+1)); echo "  FAIL numeric fast path"; }
code -H "$K" "$B/bus/topics?under=HTTP" >/dev/null; echo "       topics -> $(cat /tmp/body)"
grep -q '"path":"HTTP/meter"' /tmp/body && { pass=$((pass+1)); echo "  ok   subtree query returns the child"; } || { fail=$((fail+1)); echo "  FAIL subtree query"; }
code -H "$K" "$B/bus/deltas?topic=HTTP/meter" >/dev/null
grep -q '"count":1' /tmp/body && { pass=$((pass+1)); echo "  ok   timeline returns the one change"; } || { fail=$((fail+1)); echo "  FAIL timeline: $(cat /tmp/body)"; }
code -H "$K" "$B/bus/sessions" >/dev/null
grep -q '"state":"live"' /tmp/body && { pass=$((pass+1)); echo "  ok   the session reads back live"; } || { fail=$((fail+1)); echo "  FAIL session state: $(cat /tmp/body)"; }
t "close the session" 200 "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{"reason":"test done"}' $B/bus/sessions/$S/close)"
t "closing twice 409"  409 "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{}' $B/bus/sessions/$S/close)"

echo
echo "$([ $fail -eq 0 ] && echo PASSED || echo FAILED) ($pass passed, $fail failed)"
exit $([ $fail -eq 0 ] && echo 0 || echo 1)
