#!/usr/bin/env bash
# DATABASE.server.SQL — Storage-Portal's nginx route contract. ONE local command:
#     PODS/POD.database/DATABASE.server.SQL/SRC/tests/portal-routes.sh
# Builds Docker/Dockerfile (repo-root context, as compose does), starts it on a
# THROWAWAY internal network beside portal_stub.py (aliased as every upstream),
# and sends every row of portal_routes.tsv through it. Publishes no port and
# touches nothing of the bench's; all it starts is apk-portal-test-<pid>-* and is
# removed on exit. Exit 0 = every route as expected.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../../../.." && pwd)"
PY="${APK_ROUTE_TEST_PYTHON:-python:3.12-slim}"
IMAGE=storage-portal:route-test
ID="apk-portal-test-$$"
cleanup() { docker rm -f "$ID-portal" "$ID-stub" >/dev/null 2>&1 || true; docker network rm "$ID" >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "== build $IMAGE"
docker build -q -f "$ROOT/PODS/POD.database/DATABASE.server.SQL/Docker/Dockerfile" -t "$IMAGE" "$ROOT" >/dev/null
docker network create --internal "$ID" >/dev/null
docker run -d --name "$ID-stub" --network "$ID" \
    --network-alias web-static --network-alias os-api --network-alias snmp \
    --network-alias php --network-alias scan-api \
    --mount "type=bind,source=$HERE,target=/t,readonly" "$PY" python -I /t/portal_stub.py >/dev/null
for _ in $(seq 50); do docker logs "$ID-stub" 2>&1 | grep -q 'stub: ready' && break; sleep 0.2; done
docker run -d --name "$ID-portal" --network "$ID" --network-alias portal "$IMAGE" >/dev/null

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
echo PASS
