#!/usr/bin/env python3
"""CI signing helper (no publish, no GitHub write, no execution of tag code).
Use only in an isolated trusted job after successful exact-SHA gates and approval.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile
import time
import uuid

REPO = "nixlovemi/pg-body-tracker"
TAG = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,79}\Z")
SHA = re.compile(r"[a-f0-9]{40}\Z")


def sign(manifest: Path, key: Path, out: Path, tag: str, sha: str, sequence: int, ttl: int, approved: bool):
    if (not approved or not TAG.fullmatch(tag) or ".." in tag or tag.endswith(".lock")
            or not SHA.fullmatch(sha) or not 1 <= sequence <= 2147483647 or not 1 <= ttl <= 3600):
        raise ValueError("invalid signing inputs")
    st = key.lstat()
    if not stat.S_ISREG(st.st_mode) or st.st_nlink != 1 or st.st_mode & 0o077 or not 1 <= st.st_size <= 16384:
        raise ValueError("private key must be a protected regular file")
    # Read public details only; never print key material or OpenSSL diagnostics.
    details = subprocess.check_output(
        ["openssl", "pkey", "-in", str(key), "-passin", "pass:", "-text_pub", "-noout"],
        stderr=subprocess.DEVNULL)
    bits = re.search(rb"Public-Key: \((\d+) bit\)", details)
    if not bits or not 3072 <= int(bits.group(1)) <= 8192 or b"Modulus:" not in details and b"modulus:" not in details:
        raise ValueError("RSA 3072-8192 bit key required")
    if not manifest.is_file() or manifest.is_symlink() or manifest.stat().st_size > 24*1024**2:
        raise ValueError("invalid manifest")
    raw = manifest.read_bytes()
    m = json.loads(raw)
    if m.get("schema") != 1 or m.get("tag") != tag or m.get("commit") != sha:
        raise ValueError("manifest identity mismatch")
    now = int(time.time())
    data = {"schema": 1, "repository": REPO, "environment": "production", "request_id": str(uuid.uuid4()),
            "sequence": sequence, "tag": tag, "commit": sha, "manifest_sha256": hashlib.sha256(raw).hexdigest(),
            "issued_at": now, "expires_at": now + ttl, "approved": True}
    body = (json.dumps(data, sort_keys=True, separators=(",", ":"), ensure_ascii=True) + "\n").encode()
    # Fresh private output directory; no partial public request on signing failure.
    os.umask(0o077)
    if out.exists() or out.is_symlink():
        raise ValueError("output already exists")
    with tempfile.TemporaryDirectory(prefix=".request-", dir=out.parent) as tmp:
        tmp = Path(tmp)
        request = tmp / "request.json"
        signature = tmp / "request.sig"
        request.write_bytes(body)
        subprocess.run(["openssl", "dgst", "-sha256", "-sign", str(key), "-passin", "pass:",
                        "-out", str(signature), str(request)], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        if signature.stat().st_size != (int(bits.group(1))+7)//8:
            raise ValueError("unexpected signature length")
        out.mkdir(mode=0o700)
        request.rename(out/"request.json")
        signature.rename(out/"request.sig")
    return data


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manifest", type=Path, required=True)
    parser.add_argument("--key", type=Path, required=True)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--tag", required=True)
    parser.add_argument("--sha", required=True)
    parser.add_argument("--sequence", type=int, required=True)
    parser.add_argument("--ttl", type=int, default=1800)
    parser.add_argument("--approved", action="store_true")
    args = parser.parse_args()
    try:
        sign(args.manifest, args.key, args.out, args.tag, args.sha, args.sequence, args.ttl, args.approved)
    except (OSError, ValueError, TypeError, subprocess.SubprocessError):
        print("Request signing rejected.", file=sys.stderr)
        return 1
    print("Request signed; not published.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
