"""Synthetic git tags/builds only: no server, no external requests."""
import importlib.util
import json
import hashlib
import os
import shutil
from pathlib import Path
import subprocess
import tarfile
import tempfile
import unittest

SPEC = importlib.util.spec_from_file_location("packager", Path(__file__).resolve().parents[1] / "deploy-tag-package.py")
P = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(P)


class PackageTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name) / "checkout"
        self.root.mkdir()
        self.out = Path(self.temp.name) / "output"
        self.git("init", "-q")
        self.git("config", "user.email", "fixture@example.invalid")
        self.git("config", "user.name", "fixture")
        sources = set(P.POLICY["source_files"] + P.POLICY["required_runtime"])
        for p in sources:
            if not p.startswith("vendor/"):
                self.write(p, "tagged runtime")
        self.write("composer.lock", '{"packages":[{"name":"fixture/runtime","version":"1.0.0"}]}')
        self.write("package.json", '{"private":true}')
        self.write("package-lock.json", '{"lockfileVersion":3}')
        self.write("app/Policies/SamplePolicy.php", "policy")
        self.write("app/Http/Middleware/SampleMiddleware.php", "middleware")
        self.write("public/template/asset.css", "asset")
        self.write("public/.htaccess", "legacy rewrite")
        self.write(".htaccess", "legacy rewrite")
        self.write("public/sitemap.xml", "tracked but preserve")
        self.write("public/img/users/old.jpg", "photo-like synthetic")
        self.write("storage/app/.gitignore", "data folder")
        self.write("scripts/cron/new-task.php", "future runtime cron")
        self.write("scripts/cron/README.md", "not runtime")
        self.write("tests/Example.php", "dev only")
        self.write("database/seeders/Example.php", "seed excluded")
        self.git("add", ".")
        self.git("commit", "-qm", "synthetic tag")
        self.git("tag", "fixture-1")
        self.sha = self.git("rev-parse", "HEAD").strip()
        self.write("vendor/autoload.php", "autoload")
        self.write("vendor/composer/installed.json", '{"dev":false,"packages":[{"name":"fixture/runtime","version":"1.0.0"}]}')
        self.write("vendor/fixture/runtime/tool", "binary")
        (self.root / "vendor/fixture/runtime/tool").chmod(0o755)
        self.write("public/js/app.js", "compiled js")
        self.write("public/css/app.css", "compiled css")
        self.write("public/mix-manifest.json", '{"/js/app.js":"/js/app.js","/css/app.css":"/css/app.css"}')
        self.write(".env", "DO NOT PACKAGE")
        self.write("public/uploads/new.jpg", "DO NOT PACKAGE")
        self.write("public/storage/private.txt", "DO NOT PACKAGE")
        self.write("public/img/users/new.jpg", "DO NOT PACKAGE")
        self.write("storage/logs/private.log", "DO NOT PACKAGE")
        self.write("bootstrap/cache/config.php", "DO NOT PACKAGE")
        self.write("public/untracked.txt", "DO NOT PACKAGE")
        self.write("scripts/server-only.php", "DO NOT PACKAGE")

    def git(self, *args):
        return subprocess.check_output(["git", "-C", str(self.root), *args], text=True)

    def write(self, name, content):
        p = self.root / name
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(content)

    def make(self, out=None, tag="fixture-1", sha=None):
        return P.package(self.root, out or self.out, tag, sha or self.sha)

    def test_complete_managed_runtime_preserves_data(self):
        self.make()
        m = json.loads((self.out / "manifest.json").read_text())
        self.assertEqual(self.sha, m["commit"])
        with tarfile.open(self.out / "runtime.tar.gz") as t:
            files = {f.name: f for f in t.getmembers()}
            self.assertEqual(set(files), {f["path"] for f in m["files"]})
            for p in ["app/Policies/SamplePolicy.php", "app/Http/Middleware/SampleMiddleware.php",
                      "public/template/asset.css", "scripts/email-queue-dispatch.php", "scripts/cron/new-task.php",
                      "vendor/autoload.php", "resources/views/layout/partials/google-analytics.blade.php"]:
                self.assertIn(p, files)
            self.assertEqual(0o755, files["vendor/fixture/runtime/tool"].mode)
            for p in [".env", ".htaccess", "public/.htaccess", "public/sitemap.xml",
                      "public/img/users/old.jpg", "public/img/users/new.jpg", "public/uploads/new.jpg",
                      "public/storage/private.txt", "storage/logs/private.log", "bootstrap/cache/config.php",
                      "public/untracked.txt", "scripts/server-only.php", "scripts/cron/README.md", "tests/Example.php",
                      "database/seeders/Example.php"]:
                self.assertNotIn(p, files)

    def test_deterministic_archive(self):
        self.make()
        second = self.out.parent / "second"
        self.make(second)
        for name in ("manifest.json", "runtime.tar.gz"):
            self.assertEqual((self.out / name).read_bytes(), (second / name).read_bytes())

    def test_wrong_tag_or_commit_rejected(self):
        with self.assertRaises((ValueError, subprocess.CalledProcessError)):
            self.make(tag="nonexistent")
        with self.assertRaises(ValueError):
            self.make(sha="a"*40)

    def test_modified_tracked_file_rejected(self):
        self.write("app/Policies/SamplePolicy.php", "tampered")
        with self.assertRaises(ValueError):
            self.make()

    def test_symlinked_vendor_rejected(self):
        (self.root / "vendor/fixture/runtime/tool").unlink()
        (self.root / "vendor/fixture/runtime/tool").symlink_to(self.root / ".env")
        with self.assertRaises(ValueError):
            self.make()

    def test_symlinked_parent_rejected(self):
        p = self.root / "public/js"
        p.rename(self.root / "hidden-js")
        p.symlink_to(self.root / "hidden-js", target_is_directory=True)
        with self.assertRaises(ValueError):
            self.make()

    def test_dev_vendor_rejected(self):
        self.write("vendor/composer/installed.json", '{"dev":true,"packages":[{"name":"fixture/runtime","version":"1.0.0"}]}')
        with self.assertRaises(ValueError):
            self.make()

    def test_wrong_vendor_version_rejected(self):
        self.write("vendor/composer/installed.json", '{"dev":false,"packages":[{"name":"fixture/runtime","version":"2.0.0"}]}')
        with self.assertRaises(ValueError):
            self.make()

    def test_unreviewed_build_output_rejected(self):
        self.write("public/js/unexpected-chunk.js", "unexpected")
        with self.assertRaises(ValueError):
            self.make()

    def test_missing_asset_rejected(self):
        (self.root / "public/js/app.js").unlink()
        with self.assertRaises(OSError):
            self.make()

    def test_missing_lock_in_tag_rejected(self):
        self.git("rm", "package-lock.json")
        self.git("commit", "-qm", "missing lock")
        self.git("tag", "fixture-2")
        with self.assertRaises(ValueError):
            self.make(tag="fixture-2", sha=self.git("rev-parse", "HEAD").strip())

    def test_php_overlay_plan_is_read_only(self):
        php = shutil.which("php")
        if not php:
            if os.environ.get("REQUIRE_REAL_PHP") == "1":
                self.fail("CI requires PHP CLI")
            self.skipTest("PHP CLI not installed")
        self.make()
        stage = self.out.parent / "stage"
        stage.mkdir()
        with tarfile.open(self.out / "runtime.tar.gz") as archive:
            archive.extractall(stage, filter="data")
        app = self.out.parent / "ftp"
        app.mkdir()
        def live(name, value):
            target = app/name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(value)
        live("app/Policies/SamplePolicy.php", "old policy")
        live("app/Obsolete.php", "stale code")
        live("app/Changed.php", "manual change")
        live("app/ServerOnly.php", "unknown local code")
        live("private-server-file.txt", "synthetic server extra")
        live("public/img/users/patient.jpg", "synthetic photo")
        live(".env", "synthetic config")
        live("public/.htaccess", "server rules")
        live("storage/logs/private.log", "synthetic data")
        (app/"public/storage").symlink_to("../storage", target_is_directory=True)
        before = {str(p.relative_to(app)): (p.read_bytes() if p.is_file() and not p.is_symlink() else None)
                  for p in app.rglob("*")}
        manifest = self.out / "manifest.json"
        args = [php, "-d", "disable_functions=proc_open",
                str(Path(__file__).resolve().parents[1]/"deploy/plan-ftp-overlay.php"),
                "--app-root", str(app), "--stage-root", str(stage),
                "--manifest", str(manifest), "--manifest-sha256", hashlib.sha256(manifest.read_bytes()).hexdigest(),
                "--expected-sha", self.sha]
        def plan(extra=()):
            r = subprocess.run(args+list(extra), capture_output=True, text=True)
            self.assertEqual(0, r.returncode, r.stderr)
            return json.loads(r.stdout)
        first = plan()
        self.assertIn("app/Policies/SamplePolicy.php", first["replace"])
        self.assertIn("app/Http/Middleware/SampleMiddleware.php", first["create"])
        self.assertIn("app/Obsolete.php", first["unmanaged_review"])
        self.assertIn("app/ServerOnly.php", first["unmanaged_review"])
        self.assertNotIn("public/img/users/patient.jpg", json.dumps(first))
        self.assertNotIn("storage/logs/private.log", json.dumps(first))
        self.assertFalse(first["deployment_authorized"])
        self.assertIn("private-server-file.txt", first["unmanaged_root_review"])
        self.assertEqual(hashlib.sha256(b"old policy").hexdigest(),first["preimages"]["app/Policies/SamplePolicy.php"]["sha256"])
        self.assertEqual("missing",first["preimages"]["app/Http/Middleware/SampleMiddleware.php"]["kind"])
        review = self.out.parent / "review.json"
        decisions = [{"path":p,"action":"preserve"} for p in first["unmanaged_review"]+first["unmanaged_root_review"]]
        for d in decisions:
            if d["path"] == "app/Obsolete.php":
                d.update(action="quarantine",sha256=hashlib.sha256(b"stale code").hexdigest())
        approved = {"schema":1,"review_sha256":first["review_sha256"],"backup_sha256":"a"*64,"decisions":decisions}
        review.write_text(json.dumps(approved))
        reviewed = plan(["--bootstrap-review",str(review)])
        self.assertTrue(reviewed["bootstrap_review_verified"])
        self.assertFalse(reviewed["deployment_authorized"])
        self.assertIn("app/Obsolete.php",reviewed["bootstrap_quarantine_preimages"])
        def reject_review():
            self.assertNotEqual(0,subprocess.run(args+["--bootstrap-review",str(review)],capture_output=True).returncode)
        review.write_text(json.dumps({**approved,"decisions":decisions[:-1]}))
        reject_review()
        review.write_text(json.dumps(approved))
        live("app/Obsolete.php","new manual change")
        reject_review()
        live("app/Obsolete.php","stale code")
        live("app/Policies/SamplePolicy.php","new manual change")
        reject_review()
        live("app/Policies/SamplePolicy.php","old policy")
        live("vendor/unreviewed.php","legacy dependency")
        reject_review()
        (app/"vendor/unreviewed.php").unlink()
        (app/"vendor").rmdir()
        
        previous = json.loads(manifest.read_bytes())
        def entry(name, content):
            b = content.encode()
            return {"path":name,"size":len(b),"sha256":hashlib.sha256(b).hexdigest(),"mode":"0644"}
        for item in previous["files"]:
            if item["path"] == "app/Policies/SamplePolicy.php":
                item.update(entry(item["path"], "old policy"))
        previous["files"] += [entry("app/Obsolete.php","stale code"),entry("app/Changed.php","original code")]
        previous["archive"]["expanded_size"] = sum(f["size"] for f in previous["files"])
        prior = self.out.parent/"previous.json"
        prior.write_text(json.dumps(previous))
        next_plan = plan(["--previous-manifest",str(prior)])
        self.assertIn("app/Obsolete.php",next_plan["quarantine_candidates"])
        self.assertIn("app/Changed.php",next_plan["review_conflicts"])
        self.assertIn("app/ServerOnly.php",next_plan["unmanaged_review"])
        # Tampering with staged package after verification must fail.
        (stage/"app/Policies/SamplePolicy.php").write_text("tampered")
        rejected = subprocess.run(args,capture_output=True,text=True)
        self.assertNotEqual(0,rejected.returncode)
        after = {str(p.relative_to(app)): (p.read_bytes() if p.is_file() and not p.is_symlink() else None)
                 for p in app.rglob("*")}
        self.assertEqual(before,after)

    def test_output_inside_checkout_rejected(self):
        with self.assertRaises(ValueError):
            self.make(out=self.root / "out")


if __name__ == "__main__":
    unittest.main()
