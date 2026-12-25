"""
A small client for the courier API. One file, Python 3.8 or newer, no packages.

    from courier import Courier
    courier = Courier("https://COMPANY/api/v1", "ck_...")
    shipment = courier.post("/shipments", {...}, {"Idempotency-Key": "order-1001"})["data"]
    open("label.pdf", "wb").write(courier.get(f"/shipments/{shipment['number']}/label", accept="application/pdf"))

Requests that change something get an Idempotency-Key if you give none, and keep it when they are repeated, so nothing
is booked twice. Give your own (such as the order number) to be safe also when your program itself starts again.
"""
import hashlib
import hmac
import http.client
import json
import random
import re
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid


class CourierError(Exception):
    def __init__(self, message, status=0, body=None):
        super().__init__(message)
        body = body or {}
        self.status = status  # 0 when no answer came
        self.code = body.get("code")  # such as "invalid"; made for programs
        self.errors = body.get("errors") or {}  # what is wrong, by field
        self.request_id = body.get("request_id")  # tell it to support


class Courier:
    def __init__(self, base, key, tries=4):
        self._base = base.rstrip("/")
        self._key = key
        self._tries = tries

    def get(self, path, query=None, accept="application/json"):
        """A dict for JSON, bytes for a file."""
        text = urllib.parse.urlencode({k: v for k, v in (query or {}).items() if v is not None})
        return self.request("GET", path + ("?" + text if text else ""), headers={"Accept": accept})

    def post(self, path, body=None, headers=None):
        return self.request("POST", path, body or {}, headers)

    def delete(self, path):
        return self.request("DELETE", path)

    def each(self, path, query=None):
        """All rows of a list, page by page."""
        query = dict(query or {})
        while True:
            page = self.get(path, query)
            yield from page["data"]
            if page.get("next_cursor") is None:
                return
            query["cursor"] = page["next_cursor"]

    def request(self, method, path, body=None, headers=None):
        every = {"Accept": "application/json", "User-Agent": "courier-python"}
        if method == "POST":
            every["Idempotency-Key"] = str(uuid.uuid4())
        every.update(headers or {})
        every.update({"Content-Type": "application/json", "Authorization": f"Bearer {self._key}"})
        data = None if body is None else json.dumps(body, default=str).encode()

        attempt = 0
        while True:
            attempt += 1
            status, answer, content, problem = 0, {}, b"", None
            try:
                with urllib.request.urlopen(urllib.request.Request(self._base + path, data, every, method=method), timeout=60) as r:
                    content = r.read()
                    if (r.headers.get("Content-Type") or "").startswith("application/json"):
                        return json.loads(content)
                    return content
            except urllib.error.HTTPError as e:
                status, answer, content = e.code, e.headers, e.read()
            except (urllib.error.URLError, http.client.HTTPException, OSError) as e:
                problem = e

            try:
                found = json.loads(content)
            except ValueError:
                found = {}
            if not isinstance(found, dict):
                found = {}
            busy = status in (0, 429) or status >= 500 or found.get("code") == "still_running"
            wait = float(answer.get("Retry-After") or 2 ** (attempt - 1))

            # A long wait, such as for the next month, is for you to decide.
            if not busy or attempt >= self._tries or wait > 90:
                raise CourierError(found.get("message") or str(problem or f"HTTP {status}"), status, found)
            time.sleep(wait + random.random() / 4)

    @staticmethod
    def event(body, header, secret, tolerance=300):
        """
        Checks a webhook and gives its event, or raises. body is the bytes exactly as they arrived
        (Flask: request.get_data(), Django: request.body). header is the header X-Courier-Signature.
        """
        found = re.fullmatch(r"t=(\d+),v1=([0-9a-f]{64})", header or "")
        if not found or not hmac.compare_digest(hmac.new(secret.encode(), found[1].encode() + b"." + body, hashlib.sha256).hexdigest(), found[2]):
            raise CourierError("The signature is wrong")
        if abs(time.time() - int(found[1])) > tolerance:
            raise CourierError("The event is too old")
        return json.loads(body)
