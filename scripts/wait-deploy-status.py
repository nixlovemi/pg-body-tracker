#!/usr/bin/env python3
"""Wait for the exact signed request receipt; never follow redirects or log tokens."""
import argparse
import json
import os
from pathlib import Path
import re
import time
import urllib.error
import urllib.request

URL = "https://pgbodytracker.com.br/api/v1/deploy/status"
FIELDS = ("request_id","sequence","tag","commit","manifest_sha256")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def compare(status, expected):
    if not isinstance(status,dict) or set(status) != {"schema","ready",*FIELDS} or type(status["schema"]) is not int or status["schema"] != 1 or type(status["ready"]) is not bool:
        raise ValueError("invalid status")
    if not status["ready"]:
        if any(status[k] is not None for k in FIELDS):
            raise ValueError("invalid pending status")
        return False
    if type(status["sequence"]) is not int or status["sequence"] < 1:
        raise ValueError("invalid ready status")
    if status["sequence"] < expected["sequence"]:
        return False
    if any(status[k] != expected[k] for k in FIELDS):
        raise ValueError("release identity mismatch")
    return True


def wait(expected, token, url, timeout):
    if url != URL or not re.fullmatch(r"[a-f0-9]{64}",token) or not 1 <= timeout <= 3600:
        raise ValueError("invalid status configuration")
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    deadline = time.monotonic()+timeout
    while True:
        try:
            req=urllib.request.Request(URL,headers={"Authorization":"Bearer "+token,"Cache-Control":"no-cache","Accept":"application/json"})
            with opener.open(req,timeout=15) as r:
                if r.status != 200 or r.headers.get_content_type() != "application/json":
                    raise ValueError("invalid response")
                data=r.read(4097)
                if len(data)>4096: raise ValueError("oversized status")
                if compare(json.loads(data),expected): return
        except urllib.error.HTTPError as e:
            # During first deployment the route may not exist; during maintenance,
            # lock contention or rate limiting, readiness cannot be established.
            if e.code not in (404,429,503): raise ValueError("status HTTP rejected") from None
        except (urllib.error.URLError,TimeoutError):
            pass
        if time.monotonic()>=deadline: raise TimeoutError("deploy not confirmed")
        time.sleep(min(15,max(0,deadline-time.monotonic())))


if __name__ == "__main__":
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument("--request",type=Path,required=True)
    p.add_argument("--timeout",type=int,default=2700)
    a=p.parse_args()
    try:
        raw=a.request.read_bytes()
        if len(raw)>8192: raise ValueError("oversized request")
        r=json.loads(raw)
        wait(r,os.environ.get("PGBT_DEPLOY_STATUS_TOKEN",""),os.environ.get("PGBT_DEPLOY_STATUS_URL",""),a.timeout)
        print("Exact release receipt confirmed.")
    except Exception:
        p.exit(1,"Deployment confirmation unavailable or rejected.\n")
