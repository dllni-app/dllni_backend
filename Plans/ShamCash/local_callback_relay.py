"""Local-only sandbox ingress. Expose only the two payment endpoints.

Run behind an approved HTTPS tunnel, never expose the Laravel development
server itself. The provider webhook still requires authenticated JWE.
"""

import http.client
import json
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit


class Relay(BaseHTTPRequestHandler):
    server_version = "LocalPaymentRelay"
    sys_version = ""

    def log_message(self, *_args):
        # Never log callback bodies, payment URLs, or transaction identifiers.
        pass

    def respond(self, status, body=b"", content_type="text/plain; charset=utf-8"):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("Referrer-Policy", "no-referrer")
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if urlsplit(self.path).path != "/payments/shamcash/return":
            return self.respond(404)
        self.forward("GET", "/payments/shamcash/return")

    def do_POST(self):
        if self.path != "/api/webhooks/shamcash":
            return self.respond(404)
        if self.headers.get_content_type() != "application/json" or self.headers.get("Transfer-Encoding"):
            return self.respond(400)
        try:
            length = int(self.headers.get("Content-Length", "0"))
            if not 0 < length <= 20000:
                return self.respond(400)
            self.connection.settimeout(8)
            body = self.rfile.read(length)
            data = json.loads(body)
            if not isinstance(data, dict) or set(data) != {"encData"} or not isinstance(data["encData"], str):
                return self.respond(400)
        except (ValueError, OSError):
            return self.respond(400)
        self.forward("POST", "/api/webhooks/shamcash", body)

    def forward(self, method, path, body=None):
        connection = http.client.HTTPConnection("127.0.0.1", 8000, timeout=9)
        try:
            headers = {"Accept": "application/json"} if method == "POST" else {"Accept": "text/plain"}
            if body is not None:
                headers["Content-Type"] = "application/json"
            connection.request(method, path, body=body, headers=headers)
            response = connection.getresponse()
            if response.status == 200:
                if method == "GET":
                    return self.respond(200, response.read(8192))
                return self.respond(200, b'{"received":true}', "application/json")
            return self.respond(400 if response.status in (400, 401, 403, 422) else 502)
        except (OSError, http.client.HTTPException):
            return self.respond(502)
        finally:
            connection.close()


if __name__ == "__main__":
    ThreadingHTTPServer(("127.0.0.1", 8787), Relay).serve_forever()
