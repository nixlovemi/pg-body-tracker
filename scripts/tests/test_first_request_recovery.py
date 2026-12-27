"""Offline regression tests for the expired request and authenticated confirmation."""
from datetime import datetime, timezone
from email.message import Message
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import Mock, patch
from urllib.error import HTTPError


def load(name):
    path = Path(__file__).resolve().parents[1] / (name + ".py")
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


RECOVERY = load("recover-first-deploy-request")
SIGN = load("sign-deploy-request")
STATUS = load("wait-deploy-status")
NOW = RECOVERY.PREVIOUS["expires_at"] + 600
TOKEN = "a" * 64
NEW_ID = "23df4048-d289-4a06-b915-bdc5bdf76299"


def utc(timestamp):
    return datetime.fromtimestamp(timestamp, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


class FirstRequestRecoveryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory()
        cls.addClassCleanup(directory.cleanup)
        cls.directory = Path(directory.name)
        cls.key = cls.directory / "key.pem"
        cls.public = cls.directory / "public.pem"
        subprocess.run(["openssl", "genpkey", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:3072",
                        "-out", str(cls.key)], check=True, capture_output=True)
        cls.key.chmod(0o600)
        cls.public.write_bytes(subprocess.check_output(
            ["openssl", "pkey", "-in", str(cls.key), "-pubout"]
        ))

    def signed(self, raw):
        signature = subprocess.check_output(
            ["openssl", "dgst", "-sha256", "-sign", str(self.key)], input=raw
        )
        return raw, signature

    def previous(self, raw=None, now=NOW):
        files = self.signed(raw if raw is not None else RECOVERY.canonical(RECOVERY.PREVIOUS))
        with patch.object(RECOVERY, "load_commit", return_value=files):
            return RECOVERY.verify_previous(RECOVERY.PREVIOUS_REF, self.public, now)

    def evidence(self):
        return {
            "record": "PGBT-009-window-1", "previous_ref": RECOVERY.PREVIOUS_REF,
            "previous_request_id": RECOVERY.PREVIOUS["request_id"],
            "checked_at": utc(NOW - 180), "ledger": RECOVERY.INITIAL_LEDGER.copy(),
            **dict.fromkeys(RECOVERY.ATTESTED, True),
        }

    def test_expired_unconsumed_request_and_fresh_replacement(self):
        previous = self.previous()
        RECOVERY.verify_evidence(json.dumps(self.evidence()), NOW)
        # Exercise the real signer with a synthetic manifest and a matching fixture digest.
        with tempfile.TemporaryDirectory(dir=self.directory) as directory:
            package = Path(directory)
            manifest = package / "manifest.json"
            manifest.write_text(json.dumps({"schema": 1, "tag": previous["tag"], "commit": previous["commit"]}))
            with patch.object(SIGN.time, "time", return_value=NOW):
                request = SIGN.sign(manifest, self.key, package / "new", previous["tag"],
                                    previous["commit"], 1, 3600, True)
            fixture_previous = dict(previous, manifest_sha256=request["manifest_sha256"])
            raw = (package / "new/request.json").read_bytes()
            sig = (package / "new/request.sig").read_bytes()
            self.assertEqual(RECOVERY.verify_replacement(fixture_previous, raw, sig, self.public, None, NOW), request)
            self.assertEqual(RECOVERY.verify_replacement(fixture_previous, raw, sig, self.public,
                                                         request["request_id"], NOW + 4000), request)
            with self.assertRaisesRegex(ValueError, "timestamps"):
                RECOVERY.verify_replacement(fixture_previous, raw, sig, self.public, None, NOW + 4000)
            with self.assertRaisesRegex(ValueError, "UUID"):
                RECOVERY.verify_replacement(fixture_previous, raw, sig, self.public, NEW_ID, NOW)

    def test_still_valid_request_blocks_recovery(self):
        with self.assertRaisesRegex(ValueError, "still valid"):
            self.previous(now=RECOVERY.PREVIOUS["expires_at"] - 1)

    def test_signature_serialization_and_exact_identity(self):
        raw = RECOVERY.canonical(RECOVERY.PREVIOUS)
        _, signature = self.signed(raw)
        wrong = bytes([signature[0] ^ 1]) + signature[1:]
        with patch.object(RECOVERY, "load_commit", return_value=(raw, wrong)):
            with self.assertRaisesRegex(ValueError, "signature"):
                RECOVERY.verify_previous(RECOVERY.PREVIOUS_REF, self.public, NOW)
        for invalid, reason in (
            (raw.rstrip(), "serialization"),
            (raw.replace(b'"sequence":1', b'"sequence":1,"sequence":1'), "Duplicate"),
            (RECOVERY.canonical(dict(RECOVERY.PREVIOUS, sequence=True)), "identity"),
            (RECOVERY.canonical(dict(RECOVERY.PREVIOUS, request_id=NEW_ID)), "identity"),
        ):
            with self.subTest(reason=reason), self.assertRaisesRegex(ValueError, reason):
                self.previous(raw=invalid)

    def test_changed_ref_and_wrong_parent_rejected(self):
        with self.assertRaisesRegex(ValueError, "ref changed"):
            RECOVERY.verify_previous("b" * 40, self.public, NOW)
        child = "a" * 40
        for parents in ([child, "b" * 40], [child, RECOVERY.PREVIOUS_REF, "b" * 40]):
            with patch.object(RECOVERY, "git", return_value=" ".join(parents).encode()):
                with self.assertRaisesRegex(ValueError, "history"):
                    RECOVERY.load_commit(child, RECOVERY.PREVIOUS_REF)

    def test_git_tree_requires_two_regular_blobs(self):
        with tempfile.TemporaryDirectory(dir=self.directory) as directory:
            root = Path(directory)

            def git(*args):
                return subprocess.check_output(
                    ["git", "-C", directory, "-c", "user.name=Fixture",
                     "-c", "user.email=fixture@example.invalid", *args], stderr=subprocess.DEVNULL,
                )

            def commit():
                git("add", ".")
                git("commit", "--quiet", "-m", "Fixture request")
                return git("rev-parse", "HEAD").decode().strip()

            git("init", "--quiet", "--object-format=sha1")
            bootstrap = root / "bootstrap.json"
            bootstrap.write_text('{"schema":1,"sequence":0}\n')
            parent = commit()
            bootstrap.unlink()
            expected = self.signed(RECOVERY.canonical(RECOVERY.PREVIOUS))
            for name, data in zip(("request.json", "request.sig"), expected):
                (root / name).write_bytes(data)
            child = commit()
            with patch.object(RECOVERY, "git", side_effect=git):
                self.assertEqual(tuple(RECOVERY.load_commit(child, parent)), expected)
                (root / "extra").touch()
                invalid = commit()
                with self.assertRaisesRegex(ValueError, "tree"):
                    RECOVERY.load_commit(invalid, child)

    def test_observed_ledger_and_disarmed_host_evidence_required(self):
        for ledger in [
            dict(RECOVERY.INITIAL_LEDGER, highest_sequence=1),
            dict(RECOVERY.INITIAL_LEDGER, highest_sequence=False),
            dict(RECOVERY.INITIAL_LEDGER, status="resolved"),
            dict(RECOVERY.INITIAL_LEDGER, request_id=RECOVERY.PREVIOUS["request_id"]),
        ]:
            with self.assertRaisesRegex(ValueError, "idle/0"):
                RECOVERY.verify_evidence(json.dumps(dict(self.evidence(), ledger=ledger)), NOW)
        for flag in RECOVERY.ATTESTED:
            with self.assertRaisesRegex(ValueError, "Operational block"):
                RECOVERY.verify_evidence(json.dumps(dict(self.evidence(), **{flag: False})), NOW)
        for bad_time in (NOW - 901, NOW + 1):
            with self.assertRaisesRegex(ValueError, "15 minutes"):
                RECOVERY.verify_evidence(json.dumps(dict(self.evidence(), checked_at=utc(bad_time))), NOW)

    def test_original_artifact_identity_and_expiration(self):
        artifact = {"id": 17947768338, "expired": False, "expires_at": utc(NOW + 1),
                    "workflow_run": {"id": 52041273791, "head_sha": RECOVERY.PREVIOUS["commit"]}}
        RECOVERY.verify_artifact(artifact, NOW)
        for update in ({"id": 7}, {"expired": True}, {"expires_at": utc(NOW)}, {"workflow_run": {"id": 7}}):
            with self.assertRaisesRegex(ValueError, "Original artifact"):
                RECOVERY.verify_artifact(dict(artifact, **update), NOW)


class StatusClientTest(unittest.TestCase):
    def setUp(self):
        self.expected = dict(RECOVERY.PREVIOUS, request_id=NEW_ID)
        self.ready = dict(schema=1, ready=True, **{field: self.expected[field] for field in STATUS.FIELDS})
        self.pending = dict(schema=1, ready=False, **dict.fromkeys(STATUS.FIELDS))

    def response(self, payload, mime="application/json"):
        response = Mock(status=200, headers=Message())
        response.headers["Content-Type"] = mime
        response.read.side_effect = io.BytesIO(payload).read
        response.__enter__ = Mock(return_value=response)
        response.__exit__ = Mock(return_value=False)
        return response

    def wait(self, *responses, token=TOKEN, exact=True):
        opener = Mock()
        opener.open.side_effect = responses
        with patch.object(STATUS.urllib.request, "build_opener", return_value=opener), \
             patch.object(STATUS.time, "sleep"), patch.object(STATUS.time, "monotonic", side_effect=[0, 0, 0, 1, 1, 2]):
            try:
                STATUS.wait(self.expected, token, STATUS.URL, 2, exact=exact)
            finally:
                for call in opener.open.call_args_list:
                    self.assertEqual(call.args[0].get_header("Authorization"), "Bearer " + token)

    def test_http_200_html_is_rejected_without_reading_body(self):
        html = self.response(b"<html>private details</html>", "text/html; charset=UTF-8")
        with self.assertRaisesRegex(ValueError, "HTTP 200 requires application/json"):
            self.wait(html)
        html.read.assert_not_called()

    def test_pending_json_then_exact_receipt(self):
        self.wait(self.response(json.dumps(self.pending).encode()), self.response(json.dumps(self.ready).encode()))

    def test_pending_json_times_out(self):
        with self.assertRaisesRegex(TimeoutError, "pending JSON receipt"):
            self.wait(*(self.response(json.dumps(self.pending).encode()) for _ in range(3)))

    def test_divergent_receipt_fields(self):
        for field in STATUS.FIELDS:
            bad = dict(self.ready, **{field: 2 if field == "sequence" else "different"})
            with self.subTest(field=field), self.assertRaisesRegex(ValueError, "identity mismatch"):
                self.wait(self.response(json.dumps(bad).encode()))

    def test_wrong_token_and_transient_http_404_in_normal_flow(self):
        def unauthorized():
            return HTTPError(STATUS.URL, 404, "private details", Message(), io.BytesIO(b"private body"))

        with self.assertRaisesRegex(ValueError, "HTTP 404 rejected"):
            self.wait(unauthorized(), token="b" * 64)
        self.wait(unauthorized(), self.response(json.dumps(self.ready).encode()), exact=False)
        with self.assertRaisesRegex(TimeoutError, "Last observation: HTTP 404"):
            self.wait(*(unauthorized() for _ in range(3)), exact=False)

    def test_malformed_json_keeps_body_out_of_diagnostic(self):
        with self.assertRaisesRegex(ValueError, r"^Invalid status JSON\.$"):
            self.wait(self.response(b"private body"))


if __name__ == "__main__":
    unittest.main()
