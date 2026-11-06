"""Every HTTP upstream Storage-Portal proxies to, as one stub that says who it is.

Run by portal-routes.sh on a throwaway network, aliased web-static (80),
os-api (8080), snmp (8140), bim (8150) and Broker-Mosquitto (9001, the bus WebSocket
behind /mqtt — a plain GET here proves the route, not the upgrade), and also php / scan-api so nginx's static
`fastcgi_pass php:9000` resolves at start (those answer nothing on 9000, so a
FastCGI route reads as a 502 — reached, not served). Stdlib only.
"""
import json
import socketserver
import threading
from http.server import BaseHTTPRequestHandler

PORTS = {'web-static': 80, 'os-api': 8080, 'snmp': 8140, 'Broker-Mosquitto': 9001, 'bim': 8150}


def handler_for(name):
    class Handler(BaseHTTPRequestHandler):
        def answer(self):
            length = int(self.headers.get('Content-Length') or 0)
            if length:
                self.rfile.read(length)
            body = json.dumps({'upstream': name, 'method': self.command, 'path': self.path}).encode()
            status = 404 if name == 'os-api' and '/unsaved' in self.path else 200
            self.send_response(status)
            self.send_header('X-Stub-Upstream', name)
            self.send_header('Content-Type', 'application/json')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            if self.command != 'HEAD':
                self.wfile.write(body)

        do_GET = do_HEAD = do_POST = do_PUT = answer

        def log_message(self, *args):
            pass
    return Handler


class Server(socketserver.ThreadingMixIn, socketserver.TCPServer):
    allow_reuse_address = True
    daemon_threads = True


for name, port in PORTS.items():
    threading.Thread(target=Server(('0.0.0.0', port), handler_for(name)).serve_forever,
                     daemon=True).start()
print('stub: ready', flush=True)
threading.Event().wait()
