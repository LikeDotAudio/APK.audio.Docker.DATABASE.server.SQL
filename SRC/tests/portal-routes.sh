#!/usr/bin/env bash
# DATABASE.server.SQL — Storage-Portal's nginx route contract. ONE local command:
#     PODS/POD.database/DATABASE.server.SQL/SRC/tests/portal-routes.sh
# Builds Docker/Dockerfile (repo-root context, as compose does), starts it on a
# THROWAWAY network beside portal_stub.py (aliased as every upstream), sends
# every row of portal_routes.tsv through it, then checks the /api/files/ store
# from three places (file_store_check.py): in-network (may write), a second
# network posing as the macvlan LAN (APK_LAN_PORTAL_IP — must not), and the
# host through a published RANDOM LOOPBACK port (arrives from the bridge
# gateway — must not, without the gateway credential). Touches nothing of the
# bench's; all it starts is apk-portal-test-<pid>-* and is removed on exit.
# Exit 0 = every route and every file-store rule as expected.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../../../.." && pwd)"
PY="${APK_ROUTE_TEST_PYTHON:-python:3.12-slim}"
IMAGE=storage-portal:route-test
ID="apk-portal-test-$$"
cleanup() {
    docker rm -f "$ID-portal" "$ID-stub" >/dev/null 2>&1 || true
    docker network rm "$ID" "$ID-lan" >/dev/null 2>&1 || true
    docker volume rm "$ID-files" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# APK_ROUTE_TEST_IMAGE=<an image already built from Docker/Dockerfile> skips the
# build and runs THIS checkout's nginx.conf and file-store start scripts in it
# (bind-mounted over the baked copies): the routes and the store rules are
# checked without building anything. Without it the image is built, as compose does.
MOUNTS=()
if [ -n "${APK_ROUTE_TEST_IMAGE:-}" ]; then
    IMAGE="$APK_ROUTE_TEST_IMAGE"
    SQL="$ROOT/PODS/POD.database/DATABASE.server.SQL/SRC"
    echo "== no build: $IMAGE with this checkout's nginx.conf and file-store scripts"
    MOUNTS=(--mount "type=bind,source=$SQL/nginx.conf,target=/etc/nginx/conf.d/default.conf,readonly"
            --mount "type=bind,source=$SQL/portal/file-store/40-apk-file-store.sh,target=/docker-entrypoint.d/40-apk-file-store.sh,readonly"
            --mount "type=bind,source=$SQL/portal/file-store/50-apk-file-retention.sh,target=/docker-entrypoint.d/50-apk-file-retention.sh,readonly")
else
    echo "== build $IMAGE"
    docker build -q -f "$ROOT/PODS/POD.database/DATABASE.server.SQL/Docker/Dockerfile" -t "$IMAGE" "$ROOT" >/dev/null
fi
# A test-only credential, minted the way the gateway's is (bcrypt, by Caddy).
CADDY="${APK_ROUTE_TEST_CADDY:-caddy:2-alpine}"
HASH="$(docker run --rm "$CADDY" caddy hash-password --plaintext route-test)"
# Not --internal: the host check needs a published (loopback, random) port.
docker network create "$ID" >/dev/null
docker network create --subnet 10.231.77.0/24 "$ID-lan" >/dev/null
docker volume create "$ID-files" >/dev/null
docker run -d --name "$ID-stub" --network "$ID" \
    --network-alias web-static --network-alias os-api --network-alias snmp --network-alias bim \
    --network-alias php --network-alias scan-api --network-alias Broker-Mosquitto \
    --mount "type=bind,source=$HERE,target=/t,readonly" "$PY" python -I /t/portal_stub.py >/dev/null
for _ in $(seq 50); do docker logs "$ID-stub" 2>&1 | grep -q 'stub: ready' && break; sleep 0.2; done
# Created, wired to both networks, THEN started: the file store's start script
# reads the NICs, and must see the "LAN" one to deny it.
docker create --name "$ID-portal" --network "$ID" --network-alias portal \
    -p 127.0.0.1::80 -e APK_LAN_PORTAL_IP=10.231.77.10 -e APK_GATEWAY_PASSWORD_HASH="$HASH" \
    -e APK_FILES_RETENTION_HOURS=1 -e APK_FILES_SWEEP_SECONDS=2 \
    --mount "type=volume,source=$ID-files,target=/srv/apk-files" "${MOUNTS[@]}" "$IMAGE" >/dev/null
docker network connect --ip 10.231.77.10 "$ID-lan" "$ID-portal"
docker start "$ID-portal" >/dev/null

echo "== routes ($HERE/portal_routes.tsv)"
docker run --rm -i --network "$ID" --mount "type=bind,source=$HERE,target=/t,readonly" "$PY" python -I - <<'PY'
import http.client, json, sys, time
for _ in range(50):
    try:
        http.client.HTTPConnection('portal', 80, timeout=2).request('GET', '/status.json'); break
    except OSError:
        time.sleep(0.2)
fail = total = 0
for line in open('/t/portal_routes.tsv'):
    if line.startswith('#') or not line.strip():
        continue
    method, path, status, upstream, seen = line.rstrip('\n').split('\t')
    total += 1
    c = http.client.HTTPConnection('portal', 80, timeout=10)
    c.request(method, path, body=b'{}' if method in ('POST', 'PUT') else None)
    r = c.getresponse(); data = r.read()
    got_up = r.getheader('X-Stub-Upstream') or '-'
    problems = []
    if r.status != int(status): problems.append(f'status {r.status} != {status}')
    if got_up != upstream: problems.append(f'upstream {got_up} != {upstream}')
    if seen != '-':
        got = r.getheader('Location') if 300 <= r.status < 400 else json.loads(data or b'{}').get('path')
        if got != seen: problems.append(f'seen {got!r} != {seen!r}')
    if r.getheader('Cache-Control') not in ('no-cache', 'no-store'):
        problems.append(f'Cache-Control {r.getheader("Cache-Control")!r}')
    # The bare-alias prefix locations carry the Sunset; the GANTT project
    # location (a regex, either spelling) is os-api's and does not.
    bare = (path.startswith('/OS/') or path.startswith('/Softapps/')) and '/TIME.gantt/' not in path
    if bare != (r.getheader('Sunset') == 'Sat, 01 May 2027 00:00:00 GMT'):
        problems.append(f'Sunset {r.getheader("Sunset")!r} on {"a bare alias" if bare else "a canonical path"}')
    fail += bool(problems)
    print(('FAIL ' if problems else 'ok   ') + f'{method:4} {path} -> {r.status} {got_up}' + (f'  [{"; ".join(problems)}]' if problems else ''))
print(f'{total - fail}/{total} routes as expected')
sys.exit(1 if fail else 0)
PY
echo "== file store (/api/files/)"
HOST_PORT="$(docker port "$ID-portal" 80/tcp | head -1 | sed 's/.*://')"
docker run --rm --network "$ID" --mount "type=bind,source=$HERE,target=/t,readonly" "$PY" \
    python -I /t/file_store_check.py in-network http://portal
docker run --rm --network "$ID-lan" --mount "type=bind,source=$HERE,target=/t,readonly" "$PY" \
    python -I /t/file_store_check.py lan http://10.231.77.10
python3 -I "$HERE/file_store_check.py" host "http://127.0.0.1:$HOST_PORT"
echo "== retention (APK_FILES_RETENTION_HOURS=1, swept every 2 s)"
# Back-date one stored job's file by 2 h (older than the retention) and plant a
# back-dated file OUTSIDE the retained prefix; keep the other jobs fresh.
docker exec "$ID-portal" sh -c '
    touch -d "$(date -u -d @$(( $(date +%s) - 7200 )) "+%Y-%m-%d %H:%M:%S")" /srv/apk-files/sample_conversion/job-lan/kick.aif
    mkdir -p /srv/apk-files/not_retained && echo keep > /srv/apk-files/not_retained/old.txt
    touch -d "$(date -u -d @$(( $(date +%s) - 7200 )) "+%Y-%m-%d %H:%M:%S")" /srv/apk-files/not_retained/old.txt
    for f in /srv/apk-files/ifc/bench-route-test/bench-20261106T120000Z.ifc /srv/apk-files/bcf/bench-route-test/issues-1.bcfzip; do
        touch -d "$(date -u -d @$(( $(date +%s) - 7200 )) "+%Y-%m-%d %H:%M:%S")" "$f"; done'
sleep 5
ret_fail=0
expect() { # name expected actual
    if [ "$2" = "$3" ]; then echo "  ok   $1"; else echo "  FAIL $1 (want $2 got $3)"; ret_fail=1; fi; }
code() { docker run --rm --network "$ID" "$PY" python -c "import http.client,sys;c=http.client.HTTPConnection('portal',80);c.request('GET',sys.argv[1]);print(c.getresponse().status)" "$1"; }
expect "a file older than the retention is deleted"       404 "$(code /api/files/sample_conversion/job-lan/kick.aif)"
expect "…and the job folder it leaves empty goes too"     no  "$(docker exec "$ID-portal" sh -c '[ -d /srv/apk-files/sample_conversion/job-lan ] && echo yes || echo no')"
expect "a fresh file is kept"                             200 "$(code /api/files/sample_conversion/job-in-network/kick.aif)"
expect "nothing outside the retained prefix is touched"   yes "$(docker exec "$ID-portal" sh -c '[ -f /srv/apk-files/not_retained/old.txt ] && echo yes || echo no')"
expect "the staging dir survives"                         yes "$(docker exec "$ID-portal" sh -c '[ -d /srv/apk-files/.tmp ] && echo yes || echo no')"
expect "an old IFC model version is never swept"          200 "$(code /api/files/ifc/bench-route-test/bench-20261106T120000Z.ifc)"
expect "an old BCF version is never swept"                200 "$(code /api/files/bcf/bench-route-test/issues-1.bcfzip)"
[ "$ret_fail" = 0 ] || exit 1

start_log="$(docker logs "$ID-portal" 2>&1)"   # captured: `| grep -q` would SIGPIPE under pipefail
grep -q '40-apk-file-store.sh: in-network writers: [1-9]' <<<"$start_log" \
    || { echo "FAIL the start script did not write an allow list"; exit 1; }
grep -q 'gateway credential: set' <<<"$start_log" \
    || { echo "FAIL the start script did not take the gateway credential"; exit 1; }
grep -qE '50-apk-file-retention.sh: deleting files under .*sample_conversion.* older than 1 h \(60 min\)' <<<"$start_log" \
    || { echo "FAIL the retention loop did not start"; exit 1; }
echo PASS
