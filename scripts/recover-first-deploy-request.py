#!/usr/bin/env python3
"""Verify the one expired first request and its incident-specific replacement."""
import argparse
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

PREVIOUS_REF = "24d4f56ac23d1a2a072ae3aaa16fcbc7108811eb"
BOOTSTRAP_REF = "24b533650a8336e29a88f6fd077b0662d9190ac5"
PREVIOUS = {
    "schema": 1, "repository": "nixlovemi/pg-body-tracker", "environment": "production",
    "request_id": "ec6fce5e-479a-4731-a45c-37d1baba5769", "sequence": 1, "tag": "beta.4.2.0",
    "commit": "e66091b41ffb7858dd09e6280e86731f98081977",
    "manifest_sha256": "d628faadf442337962a74210667dd4efd5150a5245c2e18e467c9837e76dbaa1",
    "issued_at": 1798339236, "expires_at": 1798342836, "approved": True,
}
INITIAL_LEDGER = {
    "schema": 1, "status": "idle", "highest_sequence": 0,
    "request_id": None, "commit": None, "manifest_sha256": None,
}
ATTESTED = ("no_receipt", "no_staging", "no_execution", "polling_disarmed")


class RecoveryRejected(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise RecoveryRejected(message)


def canonical(value):
    return (json.dumps(value, sort_keys=True, separators=(",", ":")) + "\n").encode()


def read_object(raw):
    def unique(pairs):
        obj = dict(pairs)
        if len(obj) != len(pairs):
            raise RecoveryRejected("Duplicate JSON fields rejected.")
        return obj

    return json.loads(raw, object_pairs_hook=unique)


def utc_timestamp(value):
    require(isinstance(value, str) and re.fullmatch(r"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ", value),
            "UTC timestamp required.")
    return datetime.strptime(value, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc).timestamp()


def verify_evidence(raw, now):
    require(0 < len(raw) <= 4096, "Operational evidence required.")
    evidence = read_object(raw)
    require(isinstance(evidence, dict) and set(evidence) == {
        "record", "checked_at", "previous_ref", "previous_request_id", "ledger", *ATTESTED,
    }, "Operational evidence fields rejected.")
    require(isinstance(evidence["record"], str)
            and re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{2,79}", evidence["record"]),
            "Private operational record identifier required.")
    require(evidence["previous_ref"] == PREVIOUS_REF
            and evidence["previous_request_id"] == PREVIOUS["request_id"],
            "Operational evidence refers to a different request.")
    require(canonical(evidence["ledger"]) == canonical(INITIAL_LEDGER),
            "Operational block: ledger must be exactly idle/0.")
    require(all(evidence[field] is True for field in ATTESTED),
            "Operational block: receipt, staging, execution and polling must be cleared by review.")
    require(0 <= now - utc_timestamp(evidence["checked_at"]) <= 900,
            "Operational block: host review must be from the last 15 minutes.")


def verify_artifact(artifact, now):
    require(type(artifact["id"]) is int and artifact["id"] == 17947768338
            and artifact["workflow_run"]["id"] == 52041273791
            and artifact["workflow_run"]["head_sha"] == PREVIOUS["commit"]
            and artifact["expired"] is False and utc_timestamp(artifact["expires_at"]) > now,
            "Original artifact unavailable or identity changed.")


def git(*args):
    return subprocess.check_output(["git", *args], stderr=subprocess.DEVNULL)


def load_commit(ref, parent):
    require(re.fullmatch(r"[a-f0-9]{40}", ref), "Invalid request ref.")
    require(git("rev-list", "--parents", "-n", "1", ref).split() == [ref.encode(), parent.encode()],
            "Unexpected request history.")
    rows = git("ls-tree", ref).splitlines()
    require(len(rows) == 2 and all(
        re.fullmatch(rb"100644 blob [a-f0-9]{40}\t" + re.escape(name), row)
        for row, name in zip(rows, (b"request.json", b"request.sig"))
    ), "Unexpected request tree.")
    files = []
    for name, limit in (("request.json", 8192), ("request.sig", 1024)):
        path = f"{ref}:{name}"
        require(0 < int(git("cat-file", "-s", path)) <= limit, "Invalid request file size.")
        files.append(git("show", path))
    return files


def authenticated(raw, signature, key):
    require(key.stat().st_size <= 8192 and key.read_bytes().startswith(b"-----BEGIN PUBLIC KEY-----"),
            "Trusted public key required.")
    details = subprocess.check_output(
        ["openssl", "pkey", "-pubin", "-in", str(key), "-text_pub", "-noout"],
        stderr=subprocess.DEVNULL,
    )
    bits = re.search(rb"Public-Key: \((\d+) bit\)", details)
    require(bits and 3072 <= int(bits[1]) <= 8192 and b"modulus:" in details.lower()
            and len(signature) == (int(bits[1]) + 7) // 8, "Invalid RSA key or signature size.")
    with tempfile.TemporaryDirectory() as directory:
        sig = Path(directory) / "request.sig"
        sig.write_bytes(signature)
        check = subprocess.run(
            ["openssl", "dgst", "-sha256", "-verify", str(key), "-signature", str(sig)],
            input=raw, capture_output=True,
        )
    require(check.returncode == 0, "Request signature rejected.")
    request = read_object(raw)
    require(isinstance(request, dict) and raw == canonical(request), "Request serialization rejected.")
    return request


def verify_previous(ref, key, now):
    require(ref == PREVIOUS_REF, "Expired request ref changed.")
    request = authenticated(*load_commit(ref, BOOTSTRAP_REF), key)
    require(canonical(request) == canonical(PREVIOUS), "Expired request identity rejected.")
    require(request["expires_at"] <= now, "Previous request is still valid.")
    return request


def verify_replacement(previous, raw, signature, key, request_id, now):
    request = authenticated(raw, signature, key)
    require(set(request) == set(previous), "Replacement request fields rejected.")
    unchanged = previous.keys() - {"request_id", "issued_at", "expires_at"}
    require(canonical({field: request[field] for field in unchanged})
            == canonical({field: previous[field] for field in unchanged}),
            "Replacement request identity rejected.")
    require(isinstance(request["request_id"], str)
            and re.fullmatch(r"[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}",
                             request["request_id"])
            and request["request_id"] != previous["request_id"]
            and (request_id is None or request["request_id"] == request_id),
            "Replacement UUID rejected.")
    issued, expires = request["issued_at"], request["expires_at"]
    require(type(issued) is int and type(expires) is int
            and previous["expires_at"] <= issued <= now and expires == issued + 3600
            and (request_id is not None or expires > now),
            "Replacement request timestamps rejected.")
    return request


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    for command in ("prepublish", "confirm"):
        mode = sub.add_parser(command)
        mode.add_argument("--ref", required=True)
        mode.add_argument("--public-key", type=Path, required=True)
    sub.choices["prepublish"].add_argument("--artifact", type=Path, required=True)
    sub.choices["prepublish"].add_argument("--replacement", type=Path)
    sub.choices["confirm"].add_argument("--request-id", required=True)
    sub.choices["confirm"].add_argument("--out", type=Path, required=True)
    args = parser.parse_args()
    now = datetime.now(timezone.utc).timestamp()
    try:
        if args.command == "prepublish":
            previous = verify_previous(args.ref, args.public_key, now)
            verify_evidence(os.environ.get("PGBT_EXPIRED_REQUEST_EVIDENCE", ""), now)
            verify_artifact(read_object(args.artifact.read_bytes()), now)
            if args.replacement is not None:
                verify_replacement(previous, (args.replacement / "request.json").read_bytes(),
                                   (args.replacement / "request.sig").read_bytes(), args.public_key, None, now)
        else:
            previous = verify_previous(PREVIOUS_REF, args.public_key, now)
            raw, sig = load_commit(args.ref, PREVIOUS_REF)
            verify_replacement(previous, raw, sig, args.public_key, args.request_id, now)
            args.out.write_bytes(raw)
    except RecoveryRejected as error:
        parser.exit(1, f"{error}\n")
    except (ValueError, OSError, KeyError, TypeError, RecursionError, subprocess.SubprocessError):
        parser.exit(1, "Incident recovery validation failed.\n")


if __name__ == "__main__":
    main()
