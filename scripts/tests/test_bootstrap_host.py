"""Bootstrap tests use only isolated temporary files, no network or live DB."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
PHP = shutil.which("php")


class BootstrapHost(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name).resolve()
        self.app = self.root / "app"
        self.app.mkdir()
        (self.app / "public").mkdir()
        self.private = self.root / "private"
        self.private.mkdir(mode=0o700)
        self.control = self.private / "control"
        self.digest = subprocess.check_output(
            ["python3", str(ROOT / "scripts/build-bootstrap-control.py"), "--out", str(self.control)],
            text=True).strip()
        for path, source in [(".htaccess", "legacy-root.htaccess"), ("public/.htaccess", "legacy-public.htaccess")]:
            shutil.copyfile(self.control / source, self.app / path)
        (self.app / ".env").write_text("FIXTURE_NOT_A_SECRET=true\n")
        self.original = self.snapshot(self.app)
        # Mock only the PHP availability/status when PHP is absent; actual Bash
        # lock contention, files, symlinks, manifest and rename run in both cases.
        self.php = PHP
        if not self.php:
            if os.environ.get("REQUIRE_REAL_PHP") == "1":
                self.fail("PHP required by CI")
            fake = self.root / "php"
            fake.write_text(
                '#!/bin/bash\n'
                'if [[ "$1" == */server-release-step.php ]]; then\n'
                '  printf \'%s\\n\' \'{"schema":1,"ready":false,"phase":"idle","request_id":null,"tag":null,"commit":null}\'\n'
                'fi\nexit 0\n')
            fake.chmod(0o700)
            self.php = str(fake)

    @staticmethod
    def snapshot(root):
        return {str(p.relative_to(root)): (p.stat().st_mode, hashlib.sha256(p.read_bytes()).hexdigest())
                for p in root.rglob("*") if p.is_file()}

    def run_bootstrap(self, action="init", digest=None, doc=None):
        result = subprocess.run(
            ["bash", str(self.control / "bootstrap-host.sh"), action, str(self.app), str(doc or self.app),
             str(self.private), self.php, digest or self.digest], capture_output=True, text=True)
        self.assertEqual(self.original, self.snapshot(self.app))
        return result

    def test_init_verify_and_refuse_reinit(self):
        first = self.run_bootstrap()
        self.assertEqual(first.returncode, 0, first.stderr)
        state = self.private / "state"
        lock = state / "deploy.lock"
        inode = lock.stat().st_ino
        ledger = json.loads((state / "request-ledger.json").read_text())
        self.assertEqual((ledger["status"], ledger["highest_sequence"]), ("idle", 0))
        self.assertEqual(self.run_bootstrap("verify").returncode, 0)
        self.assertNotEqual(self.run_bootstrap().returncode, 0)
        self.assertEqual(lock.stat().st_ino, inode)
        self.assertEqual(list((self.private / "logs").iterdir()), [])
        self.assertFalse((self.control / "execute.enabled").exists())

    def test_tampered_control_before_state(self):
        (self.control / "runtime-policy.json").write_text("{}")
        self.assertNotEqual(self.run_bootstrap().returncode, 0)
        self.assertFalse((self.private / "state").exists())

    def test_wrong_digest_and_document_root(self):
        self.assertNotEqual(self.run_bootstrap(digest="0"*64).returncode, 0)
        self.assertNotEqual(self.run_bootstrap(doc=self.app/"public").returncode, 0)
        self.assertFalse((self.private / "state").exists())

    def test_unsafe_existing_state_is_not_reset(self):
        state = self.private / "state"
        state.mkdir(mode=0o700)
        file = state / "request-ledger.json"
        file.write_text("previous deployment evidence")
        file.chmod(0o600)
        self.assertNotEqual(self.run_bootstrap().returncode, 0)
        self.assertEqual(file.read_text(), "previous deployment evidence")

    def test_symlink_and_rule_drift(self):
        (self.private / "staging").symlink_to(self.app, target_is_directory=True)
        self.assertNotEqual(self.run_bootstrap().returncode, 0)
        (self.private / "staging").unlink()
        (self.app / ".htaccess").write_text("drift\n")
        self.original = self.snapshot(self.app)
        self.assertNotEqual(self.run_bootstrap().returncode, 0)
        self.assertFalse((self.private / "state").exists())

    def test_armed_or_unexpected_control_rejected(self):
        (self.control / "poll.enabled").write_text("prepare-only-v1\n")
        self.assertNotEqual(self.run_bootstrap().returncode, 0)
        self.assertFalse((self.private / "state").exists())


if __name__ == "__main__":
    unittest.main()
