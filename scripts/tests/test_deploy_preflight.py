"""Isolated preflight tests; never connect to GitHub or production."""
import hashlib
import os
from pathlib import Path
import stat
import shutil
import subprocess
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / "deploy-preflight.sh"


class PreflightTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.app = self.root / "app"
        self.doc = self.app / "public"
        self.private = self.root / "private"
        self.bin = self.root / "bin"
        self.bin.mkdir()
        for name in ("storage/app", "storage/framework", "storage/logs", "bootstrap/cache", "vendor", "public",
                     "resources/views/layout/partials"):
            (self.app / name).mkdir(parents=True, exist_ok=True)
        for name in ("artisan", "bootstrap/app.php", "composer.lock", "public/index.php", "vendor/autoload.php",
                     ".env", ".htaccess", "public/.htaccess", "public/sitemap.xml",
                     "resources/views/layout/partials/google-analytics.blade.php"):
            (self.app / name).write_text("DO-NOT-PRINT-PRODUCTION-LIKE-DATA")
        self.private.mkdir(mode=0o700)
        for name in ("control", "staging", "releases", "backups", "state", "logs"):
            (self.private / name).mkdir(mode=0o700)
        self.stub("php", "printf 'PHP 8.2.99 (cli)\\nExtensions: pdo_mysql\\n'; exit 0")
        self.stub("curl", '[[ "$1" == -q ]] || exit 99; exit 0')
        self.stub("df", "printf 'Filesystem 1024-blocks Used Available Capacity Mounted on\\nfixture 9000000 1 8000000 1%% /\\n'")
        self.env = {**os.environ, "PATH": f"{self.bin}:{os.environ['PATH']}"}

    def stub(self, name, code):
        p = self.bin / name
        p.write_text("#!/bin/bash\n" + code + "\n")
        p.chmod(0o700)

    def snapshot(self):
        return {str(p.relative_to(self.root)): (stat.S_IMODE(p.lstat().st_mode),
                hashlib.sha256(p.read_bytes()).hexdigest() if p.is_file() else None)
                for p in self.root.rglob("*")}

    def run_check(self, *extra, doc=None, private=None):
        return subprocess.run(["bash", str(SCRIPT), "--app-root", str(self.app),
                               "--document-root", str(doc or self.doc), "--private-root", str(private or self.private),
                               "--php", str(self.bin / "php"), *extra],
                              env=self.env, text=True, capture_output=True, timeout=10)

    def test_success_no_writes_or_sensitive_contents(self):
        before = self.snapshot()
        result = self.run_check()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("long-path extraction", result.stdout)
        self.assertIn("No Git checkout detected", result.stdout)
        self.assertNotIn("DO-NOT-PRINT", result.stdout + result.stderr)
        self.assertEqual(before, self.snapshot())

    def test_php_failure(self):
        self.stub("php", "exit 1")
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL PHP CLI", result.stdout)

    def test_network_failure(self):
        self.stub("curl", "echo SECRET-LIKE-ERROR >&2; exit 22")
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL HTTPS", result.stdout)
        self.assertNotIn("SECRET-LIKE-ERROR", result.stdout + result.stderr)

    def test_disk_low(self):
        result = self.run_check("--min-free-kib", "9000000")
        self.assertEqual(1, result.returncode)
        self.assertIn("insufficient or unknown", result.stdout)

    def test_private_storage_cap_reached(self):
        self.stub("du", "printf '4194304\\tfixture\\n'")
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("cap reached/exceeded", result.stdout)

    def test_private_storage_cap_configurable(self):
        self.stub("du", "printf '4000\\tfixture\\n'")
        self.assertEqual(0, self.run_check("--max-private-kib", "5000").returncode)
        self.assertEqual(1, self.run_check("--max-private-kib", "4000").returncode)

    def test_private_storage_measurement_failure(self):
        self.stub("du", "printf '1\\tfixture\\n'; exit 1")
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("usage unknown", result.stdout)

    def test_invalid_private_cap(self):
        self.assertEqual(64, self.run_check("--max-private-kib", "0").returncode)

    def test_php_without_proc_open_real_cli(self):
        real = shutil.which("php")
        if not real:
            if os.environ.get("REQUIRE_REAL_PHP") == "1":
                self.fail("CI requires real PHP CLI")
            self.skipTest("real PHP not installed")
        import shlex
        self.stub("php", f'exec {shlex.quote(real)} -d disable_functions=proc_open "$@"')
        result = self.run_check()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("WARN proc_open unavailable", result.stdout)
        self.assertIn("PHP runtime screening", result.stdout)

    def test_private_missing_does_not_create(self):
        missing = self.root / "missing"
        result = self.run_check(private=missing)
        self.assertEqual(1, result.returncode)
        self.assertFalse(missing.exists())
        self.assertIn("Private deployment root missing", result.stdout)

    def test_private_permissions(self):
        (self.private / "logs").chmod(0o755)
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL private directory: logs", result.stdout)

    def test_private_symlink_inside_web_root(self):
        link = self.root / "unsafe"
        link.symlink_to(self.doc, target_is_directory=True)
        result = self.run_check(private=link)
        self.assertEqual(1, result.returncode)
        self.assertIn("overlaps roots", result.stdout)

    def test_private_child_symlink(self):
        (self.private / "logs").rmdir()
        (self.private / "logs").symlink_to(self.private / "state", target_is_directory=True)
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL private directory: logs", result.stdout)

    def test_document_root_is_application(self):
        result = self.run_check(doc=self.app)
        self.assertEqual(1, result.returncode)
        self.assertIn("Document root equals application root", result.stdout)

    def test_git_checkout_metadata(self):
        (self.app / ".git").mkdir()
        result = self.run_check()
        self.assertEqual(0, result.returncode)
        self.assertIn("Git metadata exists", result.stdout)

    def test_missing_runtime_file(self):
        (self.app / "vendor/autoload.php").unlink()
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("vendor/autoload.php", result.stdout)

    def test_archive_failure(self):
        self.stub("tar", "exit 1")
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL gzip/USTAR", result.stdout)

    def test_analytics_partial_missing(self):
        (self.app / "resources/views/layout/partials/google-analytics.blade.php").unlink()
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL Production layout Analytics partial", result.stdout)

    def test_lock_failure(self):
        self.stub("flock", "exit 1")
        result = self.run_check()
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL flock operation failed", result.stdout)

    def test_invalid_arguments(self):
        result = self.run_check("--min-free-kib", "-1")
        self.assertEqual(64, result.returncode)


if __name__ == "__main__":
    unittest.main()
