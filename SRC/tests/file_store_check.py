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

    # THE MODEL ARCHIVE: ifc/<project>/<version>.ifc, bcf/<project>/<version>.bcfzip
    import json
    step = b"ISO-10303-21;\nHEADER;\nFILE_SCHEMA(('IFC4X3_ADD2'));\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n"
    proj = '/api/files/ifc/bench-route-test'
    s, data, r = req('GET', '/api/files/ifc/')
    check('GET ifc/ lists the projects as JSON (made at start)', s == 200 and isinstance(json.loads(data or b'null'), list), (s, data[:80]))
    s, data, r = req('GET', '/api/files/bcf/')
    check('GET bcf/ lists too', s == 200 and isinstance(json.loads(data or b'null'), list), (s, data[:80]))
    s, _, _ = req('GET', f'{proj}/')
    check('a project nobody has written is 404', s == 404, s)
    s, _, _ = req('PUT', f'{proj}/bench-20261106T120000Z.ifc', step, {'Content-Type': 'model/step'})
    check('PUT an .ifc as model/step is stored (201)', s == 201, s)
    s, _, _ = req('PUT', f'{proj}/bench-20261106T120100Z.ifc', step + b'/* v2 */\n', {'Content-Type': 'application/x-step'})
    check('…and as the alias application/x-step (201)', s == 201, s)
    s, _, _ = req('PUT', f'{proj}/bench-20261106T120200Z.ifc', step)
    check('…and with no Content-Type (201)', s == 201, s)
    s, _, _ = req('PUT', f'{proj}/bench-bad.ifc', b'{}', {'Content-Type': 'application/json'})
    check('an .ifc PUT as application/json is 415', s == 415, s)
    s, _, _ = req('GET', f'{proj}/bench-bad.ifc')
    check('…and nothing was stored', s == 404, s)
    s, data, r = req('GET', f'{proj}/bench-20261106T120000Z.ifc')
    check('GET gives the same bytes', s == 200 and data == step, (s, len(data)))
    check('…as model/step', (r.getheader('Content-Type') or '').startswith('model/step'), r.getheader('Content-Type'))
    check('…immutable', 'immutable' in (r.getheader('Cache-Control') or ''), r.getheader('Cache-Control'))
    s, _, _ = req('PUT', f'{proj}/bench-20261106T120000Z.ifc', step + b'/* changed */\n', {'Content-Type': 'model/step'})
    check('a version never changes: a second PUT to its name is 409', s == 409, s)
    s, data, _ = req('GET', f'{proj}/bench-20261106T120000Z.ifc')
    check('…the first bytes stay', data == step, len(data))
    s, data, r = req('GET', f'{proj}/')
    names = sorted(x.get('name') for x in json.loads(data or b'[]')) if s == 200 else []
    check('GET <project>/ lists every version (JSON)', names == ['bench-20261106T120000Z.ifc', 'bench-20261106T120100Z.ifc',
                                                                  'bench-20261106T120200Z.ifc'], (s, names))
    check('…never cached', r.getheader('Cache-Control') == 'no-store', r.getheader('Cache-Control'))
    s, data, _ = req('GET', '/api/files/ifc/')
    check('the project shows in ifc/', s == 200 and any(x.get('name') == 'bench-route-test' for x in json.loads(data)), data[:120])
    s, _, _ = req('PUT', f'{proj}/', step)
    check('a listing takes no PUT (403)', s == 403, s)
    s, _, _ = req('PUT', f'{proj}/bench.json', b'{}')
    check('only .ifc under ifc/ (404)', s == 404, s)
    s, _, _ = req('PUT', '/api/files/ifc/bench.ifc', step)
    check('a version sits in a project folder (404 at ifc/ itself)', s == 404, s)
    s, _, _ = req('PUT', f'{proj}/deeper/bench.ifc', step)
    check('one project level only (404)', s == 404, s)
    s, _, _ = req('PUT', '/api/files/ifc/.hidden/bench.ifc', step)
    check('a project starting with a dot is 404', s == 404, s)
    s, _, _ = req('DELETE', f'{proj}/bench-20261106T120000Z.ifc')
    check('DELETE is 405', s == 405, s)
    bcf = b'PK\x03\x04' + bytes(64)
    s, _, _ = req('PUT', '/api/files/bcf/bench-route-test/issues-1.bcfzip', bcf, {'Content-Type': 'application/zip'})
    check('PUT a .bcfzip as application/zip is stored (201)', s == 201, s)
    s, _, _ = req('PUT', '/api/files/bcf/bench-route-test/issues-2.bcfzip', bcf, {'Content-Type': 'model/step'})
    check('a .bcfzip PUT as model/step is 415', s == 415, s)
    s, data, r = req('GET', '/api/files/bcf/bench-route-test/issues-1.bcfzip')
    check('GET gives the zip back as application/zip', s == 200 and data == bcf
          and (r.getheader('Content-Type') or '').startswith('application/zip'), (s, r.getheader('Content-Type')))
    s, _, _ = req('PUT', '/api/files/bcf/bench-route-test/issues-1.bcfzip', bcf, {'Content-Type': 'application/zip'})
    check('a BCF version never changes either (409)', s == 409, s)
    s, _, _ = req('PUT', '/api/files/bcf/bench-route-test/model.ifc', step)
    check('only .bcfzip under bcf/ (404)', s == 404, s)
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
    model = f'/api/files/ifc/bench-route-test/from-{WHERE}.ifc'
    s, _, _ = req('PUT', model, b'ISO-10303-21;\n', {'Content-Type': 'model/step'})
    check('a model PUT without a credential is refused (401)', s == 401, s)
    s, _, _ = req('PUT', model, b'ISO-10303-21;\n', dict(CRED, **{'Content-Type': 'model/step'}))
    check('…and stored with the gateway credential (201)', s == 201, s)
    s, data, _ = req('GET', '/api/files/ifc/bench-route-test/bench-20261106T120000Z.ifc')
    check('model reads are open', s == 200 and data.startswith(b'ISO-10303-21;'), s)

sys.exit(1 if fails else 0)
