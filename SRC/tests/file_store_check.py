"""Storage-Portal's /api/files/ rules, from one vantage point.

    python3 file_store_check.py <in-network|lan|host> <base URL>

Run three times by portal-routes.sh. `in-network` is a container on the
portal's compose network (the worker's place): it may PUT without a
credential. `lan` is a client on the subnet the portal was told is the macvlan
LAN, and `host` reaches the published port (so arrives from the bridge
gateway): both must be refused (401) without the gateway credential and
accepted with it. Reads are open from everywhere. Stdlib only; exit 1 on any
failure.
"""
import base64
import http.client
import sys
import urllib.parse

WHERE, BASE = sys.argv[1], sys.argv[2]
url = urllib.parse.urlsplit(BASE)
CRED = {'Authorization': 'Basic ' + base64.b64encode(b'apk:route-test').decode()}
WRONG = {'Authorization': 'Basic ' + base64.b64encode(b'apk:nope').decode()}
fails = 0


def req(method, path, body=None, headers=None, length=None):
    c = http.client.HTTPConnection(url.hostname, url.port or 80, timeout=60)
    h = dict(headers or {})
    if length is not None:
        c.putrequest(method, path)
        for k, v in h.items():
            c.putheader(k, v)
        c.putheader('Content-Length', str(length))
        c.endheaders()
        c.send(body or b'')
    else:
        c.request(method, path, body=body, headers=h)
    r = c.getresponse()
    data = r.read()
    c.close()
    return r.status, data, r


def check(name, ok, detail=''):
    global fails
    fails += not ok
    print(('  ok   ' if ok else '  FAIL ') + f'[{WHERE}] {name}' + ('' if ok else f'  {detail}'))


job = f'/api/files/sample_conversion/job-{WHERE}'
audio = bytes(range(256)) * 4096          # 1 MiB

if WHERE == 'in-network':
    s, _, _ = req('PUT', f'{job}/kick.aif', audio)
    check('PUT without a credential is accepted in-network (201)', s == 201, s)
    s, data, r = req('GET', f'{job}/kick.aif')
    check('GET returns the same bytes', s == 200 and data == audio, (s, len(data)))
    check('…with Cache-Control: no-store', r.getheader('Cache-Control') == 'no-store', r.getheader('Cache-Control'))
    s, _, _ = req('PUT', f'{job}/kick.aif', b'again')
    check('a second PUT to the same name is 409, never an overwrite', s == 409, s)
    big = b'\0' * (70 * 1024 * 1024)
    s, _, _ = req('PUT', f'{job}/big.flac', big)
    check('a 70 MiB PUT is accepted (cap is 128 MiB)', s == 201, s)
    s, _, _ = req('PUT', f'{job}/huge.flac', b'x', length=200 * 1024 * 1024)
    check('a 200 MiB Content-Length is refused (413)', s == 413, s)
    s, _, _ = req('PUT', '/api/files/other_prefix/x.wav', audio)
    check('a prefix not on the allow-list is 404', s == 404, s)
    s, _, _ = req('PUT', f'{job}/.hidden', audio)
    check('a segment starting with a dot is 404', s == 404, s)
    s, _, _ = req('PUT', '/api/files/sample_conversion/.tmp/x', audio)
    check('the staging dir is not addressable', s == 404, s)
    s, _, _ = req('PUT', f'{job}/../../../../etc/evil', audio)
    check('`..` cannot climb out (not stored)', s in (400, 404, 405), s)
    s, _, _ = req('PUT', f'{job}/%2e%2e/%2e%2e/escape.wav', audio)
    check('encoded `..` cannot climb out either', s != 201, s)
    s, _, _ = req('PUT', f'{job}/a%20b.wav', audio)
    check('a segment outside [A-Za-z0-9._-] is 404', s == 404, s)
    s, _, _ = req('DELETE', f'{job}/kick.aif')
    check('DELETE is 405', s == 405, s)
    s, _, _ = req('POST', f'{job}/kick.aif', audio)
    check('POST is 405', s == 405, s)
    s, _, _ = req('GET', f'{job}/missing.wav')
    check('an absent file is 404', s == 404, s)
    s, _, _ = req('GET', '/api/files/sample_conversion/')
    check('no directory listing', s in (403, 404), s)
else:
    s, _, _ = req('PUT', f'{job}/kick.aif', audio)
    check('PUT without a credential is refused (401)', s == 401, s)
    s, _, _ = req('PUT', f'{job}/kick.aif', audio, WRONG)
    check('PUT with a wrong password is refused (401)', s == 401, s)
    s, _, _ = req('GET', f'{job}/kick.aif')
    check('…and nothing was stored', s == 404, s)
    s, _, _ = req('PUT', f'{job}/kick.aif', audio, CRED)
    check('PUT with the gateway credential is accepted (201)', s == 201, s)
    s, data, _ = req('GET', f'{job}/kick.aif')
    check('reads are open', s == 200 and data == audio, s)
    s, data, _ = req('GET', '/api/files/sample_conversion/job-in-network/kick.aif')
    check('and see what the in-network writer stored', s == 200 and data == audio, s)

sys.exit(1 if fails else 0)
