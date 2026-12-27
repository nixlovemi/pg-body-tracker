#!/usr/bin/env python3
"""Wait for the exact signed request receipt; never follow redirects or log tokens."""
import argparse
import http.client
import json
import os
from pathlib import Path
import re
import time
import urllib.error
import urllib.request

URL = "https://pgbodytracker.com.br/api/v1/deploy/status"
FIELDS = ("request_id", "sequence", "tag", "commit", "manifest_sha256")


class StatusRejected(ValueError):
    pass


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def unique_object(pairs):
    obj = dict(pairs)
    if len(obj) != len(pairs):
        raise StatusRejected("Invalid status JSON: duplicate fields.")
    return obj


def compare(status, expected, *, exact=False):
    if (not isinstance(status, dict) or set(status) != {"schema", "ready", *FIELDS}
            or type(status["schema"]) is not int or status["schema"] != 1
            or type(status["ready"]) is not bool):
        raise StatusRejected("Invalid status JSON: unexpected schema.")
    if not status["ready"]:
        if any(status[k] is not None for k in FIELDS):
            raise StatusRejected("Invalid status JSON: malformed pending receipt.")
        return False
    if type(status["sequence"]) is not int or status["sequence"] < 1:
        raise StatusRejected("Invalid status JSON: malformed receipt sequence.")
    if not exact and status["sequence"] < expected["sequence"]:
        return False
    if any(status[k] != expected[k] for k in FIELDS):
        raise StatusRejected("Release receipt identity mismatch.")
    return True


def wait(expected, token, url, timeout, *, exact=False):
    if url != URL or not re.fullmatch(r"[a-f0-9]{64}", token) or not 1 <= timeout <= 3600:
        raise StatusRejected("Invalid status configuration.")
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    deadline = time.monotonic() + timeout
    last = "no response"
    while (remaining := deadline - time.monotonic()) > 0:
        try:
            req = urllib.request.Request(URL, headers={
                "Authorization": "Bearer " + token, "Cache-Control": "no-cache", "Accept": "application/json",
            })
            with opener.open(req, timeout=min(15, remaining)) as response:
                if response.status != 200:
                    raise StatusRejected(f"Status HTTP {response.status} rejected.")
                if response.headers.get_content_type() != "application/json":
                    raise StatusRejected("Invalid status content: HTTP 200 requires application/json.")
                data = response.read(4097)
                if len(data) > 4096:
                    raise StatusRejected("Invalid status content: response exceeds 4096 bytes.")
                try:
                    status = json.loads(data, object_pairs_hook=unique_object)
                except StatusRejected:
                    raise
                except (ValueError, RecursionError):
                    raise StatusRejected("Invalid status JSON.") from None
                if compare(status, expected, exact=exact):
                    return
                last = "pending JSON receipt" if not status["ready"] else "older confirmed sequence"
        except urllib.error.HTTPError as error:
            # The existing endpoint returns 404 for both unauthenticated and missing routes.
            error.close()
            retryable = (429, 503) if exact else (404, 429, 503)
            if error.code not in retryable:
                raise StatusRejected(f"Status HTTP {error.code} rejected.") from None
            last = f"HTTP {error.code}"
        except (urllib.error.URLError, OSError, http.client.HTTPException):
            last = "transport error"
        time.sleep(min(15, max(0, deadline - time.monotonic())))
    raise TimeoutError(f"Deployment confirmation timed out. Last observation: {last}.")


if __name__ == "__main__":
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--request", type=Path, required=True)
    p.add_argument("--timeout", type=int, default=2700)
    p.add_argument("--exact", action="store_true", help="Reject a ready receipt for any other sequence.")
    a = p.parse_args()
    try:
        raw = a.request.read_bytes()
        if len(raw) > 8192:
            raise StatusRejected("Invalid status request: input exceeds 8192 bytes.")
        r = json.loads(raw)
        wait(r, os.environ.get("PGBT_DEPLOY_STATUS_TOKEN", ""), os.environ.get("PGBT_DEPLOY_STATUS_URL", ""),
             a.timeout, exact=a.exact)
        print("Exact release receipt confirmed.")
    except (StatusRejected, TimeoutError) as error:
        p.exit(1, f"{error}\n")
    except (ValueError, OSError, KeyError, TypeError, RecursionError):
        p.exit(1, "Deployment confirmation unavailable or rejected.\n")
