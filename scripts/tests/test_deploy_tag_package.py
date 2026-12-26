"""Synthetic git tags/builds only: no server, no external requests."""
import importlib.util
import json
import hashlib
import fcntl
import io
import time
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


    def fixture_signing_key(self):
        base = self.root.parent
        key = base / "synthetic-signing.pem"
        pub = base / "synthetic-public.pem"
        if not key.exists():
            subprocess.run(["openssl","genpkey","-algorithm","RSA","-pkeyopt","rsa_keygen_bits:3072","-out",str(key)],
                           check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            key.chmod(0o600)
            subprocess.run(["openssl","pkey","-in",str(key),"-pubout","-out",str(pub)],
                           check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            pub.chmod(0o600)
        return key,pub

    def fixture_sign(self,manifest,out,seq=1,extra=()):
        key,_=self.fixture_signing_key()
        args=["python3",str(Path(__file__).resolve().parents[1]/"sign-deploy-request.py"),
              "--manifest",str(manifest),"--key",str(key),"--out",str(out),"--tag","fixture-1",
              "--sha",self.sha,"--sequence",str(seq),"--approved"]
        return subprocess.run(args+list(extra),capture_output=True,text=True)

    def test_signer_authenticates_exact_bytes_and_rejects_wrong_identity(self):
        self.make()
        manifest=self.out/"manifest.json"
        signed=self.root.parent/"signed"
        r=self.fixture_sign(manifest,signed)
        self.assertEqual(0,r.returncode,r.stderr)
        data=json.loads((signed/"request.json").read_bytes())
        self.assertEqual(self.sha,data["commit"])
        self.assertEqual(hashlib.sha256(manifest.read_bytes()).hexdigest(),data["manifest_sha256"])
        self.assertEqual(1,data["sequence"])
        _,pub=self.fixture_signing_key()
        check=subprocess.run(["openssl","dgst","-sha256","-verify",str(pub),"-signature",str(signed/"request.sig"),str(signed/"request.json")],capture_output=True)
        self.assertEqual(0,check.returncode)
        r=self.fixture_sign(manifest,self.root.parent/"wrong",extra=["--tag","wrong-tag"])
        self.assertNotEqual(0,r.returncode)
        self.assertFalse((self.root.parent/"wrong").exists())

    def test_php_retention_preserves_active_recovery_and_unknown(self):
        php=shutil.which("php")
        if not php:
            if os.environ.get("REQUIRE_REAL_PHP")=="1": self.fail("PHP CLI required")
            self.skipTest("PHP CLI unavailable")
        root=self.root.parent/"retention"
        root.mkdir(mode=0o700)
        fixture=Path(__file__).resolve().parent/"fixtures/deploy-retention.php"
        r=subprocess.run([php,"-d","disable_functions=proc_open",str(fixture),str(root)],capture_output=True,text=True)
        self.assertEqual(0,r.returncode,r.stdout+r.stderr)

    def test_php_lifecycle_fail_closed_and_migration_gate(self):
        php=shutil.which("php")
        if not php:
            if os.environ.get("REQUIRE_REAL_PHP")=="1": self.fail("PHP CLI required")
            self.skipTest("PHP CLI unavailable")
        fixture=Path(__file__).resolve().parent/"fixtures/deploy-lifecycle.php"
        for fault in ("success","no-pending","pre-schema","historical-hash","unapproved-pending",
                      "unknown-ledger","overlay","migrate","post-schema","cache","internal","open","external","resume","kill"):
            with self.subTest(fault=fault):
                root=self.root.parent/("lifecycle-"+fault)
                root.mkdir(mode=0o700)
                r=subprocess.run([php,"-d","disable_functions=proc_open",str(fixture),str(root),fault],capture_output=True,text=True)
                self.assertEqual(75 if fault=="kill" else 0,r.returncode,r.stdout+r.stderr)
                if fault=="kill":
                    state=json.loads((root/"lifecycle.json").read_text())
                    self.assertEqual("migration_started",state["phase"])
                    self.assertTrue(state["database_boundary_crossed"])
                    self.assertIsNone(state["published_tag"])
                    # A new invocation must reject before it performs any effects.
                    replay=subprocess.run([php,str(fixture),str(root),"success"],capture_output=True)
                    self.assertNotEqual(0,replay.returncode)
                    self.assertEqual(state,json.loads((root/"lifecycle.json").read_text()))

    def test_php_transactional_overlay_and_recovery(self):
        php=shutil.which("php")
        if not php:
            if os.environ.get("REQUIRE_REAL_PHP")=="1": self.fail("PHP CLI required")
            self.skipTest("PHP CLI unavailable")
        self.make()
        _,pub=self.fixture_signing_key()
        deploy=Path(__file__).resolve().parents[1]/"deploy"
        manifest=self.out/"manifest.json"
        digest=hashlib.sha256(manifest.read_bytes()).hexdigest()
        signed=self.root.parent/"overlay-request"
        r=self.fixture_sign(manifest,signed)
        self.assertEqual(0,r.returncode,r.stderr)
        request=json.loads((signed/"request.json").read_text())
        for interruption in (True,False):
            sandbox=self.root.parent/("overlay-interrupt" if interruption else "overlay-complete")
            sandbox.mkdir(mode=0o700)
            app=sandbox/"app"
            private=sandbox/"private"
            app.mkdir(mode=0o700)
            private.mkdir(mode=0o700)
            def put(p,content,mode=0o600):
                p.parent.mkdir(parents=True,exist_ok=True)
                p.write_bytes(content)
                p.chmod(mode)
            def snapshot():
                return {str(p.relative_to(app)): (p.read_bytes() if p.is_file() else None,p.stat().st_mode & 0o7777)
                        for p in app.rglob("*")}
            def run(args,code):
                r=subprocess.run(args,capture_output=True,text=True)
                self.assertEqual(code,r.returncode,r.stdout+r.stderr)
                return r
            put(sandbox/".pgbt-overlay-fixture",b"PGBT_OVERLAY_FIXTURE_V1\n")
            for d in ("control","state","staging","backups","staging/incoming"):
                (private/d).mkdir(mode=0o700)
            control=private/"control"
            state=private/"state"
            incoming=private/"staging/incoming"
            put(state/"deploy.lock",b"")
            put(state/"application.lock",b"")
            put(state/"application.pause",b"sandbox-paused\n")
            put(state/"request-ledger.json",json.dumps({"schema":1,"highest_sequence":0,"request_id":None,
                "status":"idle","manifest_sha256":None,"commit":None}).encode())
            put(control/"deploy-signing-public.pem",pub.read_bytes())
            for source in (signed/"request.json",signed/"request.sig",manifest,self.out/"runtime.tar.gz"):
                put(incoming/source.name,source.read_bytes())
            obsolete=app/"app/Obsolete.php"
            policy=app/"app/Policies/SamplePolicy.php"
            put(policy,b"legacy policy",0o640)
            put(obsolete,b"legacy code",0o644)
            put(app/"vendor/legacy/file.php",b"old dependency",0o644)
            put(app/".env",b"synthetic secret")
            put(app/"public/img/users/photo.jpg",b"synthetic photo")
            put(app/"storage/logs/private.log",b"synthetic data")
            put(app/"public/.htaccess",b"server rules")
            put(app/"public/server-verification.txt",b"preserve local")
            before=snapshot()
            prefix=[php,"-d","disable_functions=proc_open"]
            run(prefix+[str(deploy/"prepare-release.php"),"--private-root",str(private),"--app-root",str(app),"--local-input"],0)
            stage=private/"staging"/("verified-"+request["request_id"])/"runtime"
            ledger=(state/"request-ledger.json").read_bytes()
            args=prefix+[str(deploy/"plan-ftp-overlay.php"),"--app-root",str(app),"--stage-root",str(stage),
                "--manifest",str(manifest),"--manifest-sha256",digest,"--expected-sha",self.sha]
            plan=json.loads(run(args,0).stdout)
            decisions=[]
            for path in plan["unmanaged_review"]+plan["unmanaged_root_review"]:
                if path in ("app/Obsolete.php","vendor/legacy/file.php"):
                    decisions.append({"path":path,"action":"quarantine","sha256":hashlib.sha256((app/path).read_bytes()).hexdigest()})
                else:
                    decisions.append({"path":path,"action":"preserve"})
            review=control/"bootstrap-review.json"
            put(review,json.dumps({"schema":1,"review_sha256":plan["review_sha256"],
                "backup_sha256":"a"*64,"decisions":decisions}).encode())
            approved=json.loads(run(args+["--bootstrap-review",str(review)],0).stdout)
            approval=hashlib.sha256((json.dumps(approved,separators=(",",":"),ensure_ascii=True)+"\n").encode()).hexdigest()
            put(control/"overlay-approval.json",json.dumps({"schema":1,"request_id":request["request_id"],
                "plan_sha256":approval}).encode())
            rehearse=prefix+[str(deploy/"rehearse-overlay.php"),"--sandbox-root",str(sandbox)]
            root=private/"backups"/("overlay-"+request["request_id"])
            put(policy,b"unapproved change",0o640)
            run(rehearse+["--apply"],1)
            self.assertFalse(root.exists())
            put(policy,b"legacy policy",0o640)
            with (state/"application.lock").open("rb") as lock:
                fcntl.flock(lock,fcntl.LOCK_SH|fcntl.LOCK_NB)
                run(rehearse+["--apply"],1)
            self.assertEqual(before,snapshot())
            self.assertFalse(root.exists())
            run(rehearse+["--apply"]+(["--interrupt-after","2"] if interruption else []),75 if interruption else 0)
            phase=lambda:json.loads((root/"phase.json").read_text())["phase"]
            self.assertEqual("applying" if interruption else "applied",phase())
            self.assertNotEqual(before,snapshot())
            for name in (".env","public/img/users/photo.jpg","storage/logs/private.log","public/.htaccess","public/server-verification.txt"):
                self.assertEqual(before[name],snapshot()[name])
            run(rehearse+["--apply"],1)
            if not interruption:
                for f in json.loads(manifest.read_text())["files"]:
                    target=app/f["path"]
                    self.assertEqual(f["sha256"],hashlib.sha256(target.read_bytes()).hexdigest())
                    self.assertEqual(int(f["mode"],8),target.stat().st_mode & 0o7777)
                self.assertFalse(obsolete.exists())
            # Unapproved drift or a damaged backup blocks rollback before changing any path.
            current=snapshot()
            old=policy.read_bytes(); mode=policy.stat().st_mode & 0o7777
            put(policy,b"manual edit",mode)
            drift=snapshot()
            run(rehearse+["--rollback"],1)
            self.assertEqual(drift,snapshot())
            put(policy,old,mode)
            self.assertEqual(current,snapshot())
            backup=root/"files"/hashlib.sha256(b"app/Policies/SamplePolicy.php").hexdigest()
            saved=backup.read_bytes()
            put(backup,b"damaged backup")
            run(rehearse+["--rollback"],1)
            self.assertEqual(current,snapshot())
            put(backup,saved)
            run(rehearse+["--rollback","--interrupt-after","1"],75)
            self.assertEqual("rolling_back",phase())
            run(rehearse+["--rollback"],0)
            self.assertEqual("rolled_back",phase())
            self.assertEqual(before,snapshot())
            run(rehearse+["--rollback"],0)
            self.assertEqual(before,snapshot())
            self.assertEqual(ledger,(state/"request-ledger.json").read_bytes())

    def test_php_preparation_auth_replay_and_archive_safety(self):
        php=shutil.which("php")
        if not php:
            if os.environ.get("REQUIRE_REAL_PHP")=="1": self.fail("PHP CLI required")
            self.skipTest("PHP CLI unavailable")
        self.make()
        key,pub=self.fixture_signing_key()
        app=self.root.parent/"live"
        app.mkdir()
        (app/".env").write_text("synthetic protected configuration")
        (app/"photo.jpg").write_bytes(b"synthetic photo")
        before={p.name:p.read_bytes() for p in app.iterdir()}
        deploy=Path(__file__).resolve().parents[1]/"deploy"
        initial={"schema":1,"highest_sequence":0,"request_id":None,"status":"idle","manifest_sha256":None,"commit":None}

        def fixture(name,manifest=None,archive=None,seq=1):
            private=self.root.parent/name
            private.mkdir(mode=0o700)
            for d in ("control","state","staging"):
                (private/d).mkdir(mode=0o700)
            incoming=private/"staging/incoming"
            incoming.mkdir(mode=0o700)
            ledger=private/"state/request-ledger.json"
            ledger.write_text(json.dumps(initial))
            ledger.chmod(0o600)
            (private/"state/deploy.lock").touch(mode=0o600)
            shutil.copyfile(pub,private/"control/deploy-signing-public.pem")
            (private/"control/deploy-signing-public.pem").chmod(0o600)
            manifest=manifest or self.out/"manifest.json"
            archive=archive or self.out/"runtime.tar.gz"
            signed=self.root.parent/(name+"-request")
            r=self.fixture_sign(manifest,signed,seq)
            self.assertEqual(0,r.returncode,r.stderr)
            for source,dest in ((signed/"request.json","request.json"),(signed/"request.sig","request.sig"),
                                (manifest,"manifest.json"),(archive,"runtime.tar.gz")):
                shutil.copyfile(source,incoming/dest)
                (incoming/dest).chmod(0o600)
            args=[php,"-d","disable_functions=proc_open",str(deploy/"prepare-release.php"),
                  "--private-root",str(private),"--app-root",str(app),"--local-input"]
            return private,incoming,ledger,args

        def run(args,success):
            r=subprocess.run(args,capture_output=True,text=True)
            self.assertEqual(success,r.returncode==0,r.stdout+r.stderr)
            self.assertEqual(before,{p.name:p.read_bytes() for p in app.iterdir()})
            return r

        private,incoming,ledger,args=fixture("valid")
        r=run(args,True)
        self.assertIn("no deployment authorized",r.stdout)
        state=json.loads(ledger.read_text())
        self.assertEqual("prepared_local",state["status"])
        self.assertEqual(1,state["highest_sequence"])
        stage=private/"staging"/("verified-"+state["request_id"])/"runtime"
        m=json.loads((incoming/"manifest.json").read_text())
        self.assertEqual({f["path"] for f in m["files"]},{str(p.relative_to(stage)) for p in stage.rglob("*") if p.is_file()})
        for f in m["files"]:
            self.assertEqual(f["sha256"],hashlib.sha256((stage/f["path"]).read_bytes()).hexdigest())
        run(args,False)
        self.assertEqual(state,json.loads(ledger.read_text()))

        _,incoming,ledger,args=fixture("tampered-signature")
        sig=bytearray((incoming/"request.sig").read_bytes()); sig[0]^=1
        (incoming/"request.sig").write_bytes(sig)
        run(args,False)
        self.assertEqual(initial,json.loads(ledger.read_text()))

        _,incoming,ledger,args=fixture("expired")
        r=json.loads((incoming/"request.json").read_bytes())
        r.update(issued_at=int(time.time())-7200,expires_at=int(time.time())-3600)
        (incoming/"request.json").write_bytes((json.dumps(r,sort_keys=True,separators=(",",":"))+"\n").encode())
        subprocess.run(["openssl","dgst","-sha256","-sign",str(key),"-out",str(incoming/"request.sig"),str(incoming/"request.json")],check=True)
        run(args,False)
        self.assertEqual(initial,json.loads(ledger.read_text()))

        _,incoming,ledger,args=fixture("wrong-environment")
        r=json.loads((incoming/"request.json").read_bytes())
        r["environment"]="uat"
        (incoming/"request.json").write_bytes((json.dumps(r,sort_keys=True,separators=(",",":"))+"\n").encode())
        subprocess.run(["openssl","dgst","-sha256","-sign",str(key),"-out",str(incoming/"request.sig"),str(incoming/"request.json")],check=True)
        run(args,False)
        self.assertEqual(initial,json.loads(ledger.read_text()))

        private,_,ledger,args=fixture("busy")
        with (private/"state/deploy.lock").open("rb") as held:
            fcntl.flock(held,fcntl.LOCK_EX|fcntl.LOCK_NB)
            run(args,False)
        self.assertEqual(initial,json.loads(ledger.read_text()))

        _,_,ledger,args=fixture("wrong-sequence",seq=2)
        run(args,False)
        self.assertEqual(initial,json.loads(ledger.read_text()))

        _,incoming,ledger,args=fixture("tampered-archive")
        with (incoming/"runtime.tar.gz").open("r+b") as f:
            f.seek(12); data=f.read(1); f.seek(12); f.write(bytes([data[0]^1]))
        run(args,False)
        self.assertEqual(initial,json.loads(ledger.read_text()))

        # Even a correctly signed envelope cannot authorize a path traversal or link.
        for mode in ("traversal","symlink"):
            malicious=self.root.parent/(mode+".tar.gz")
            with tarfile.open(malicious,"w:gz",format=tarfile.USTAR_FORMAT) as tar:
                item=tarfile.TarInfo("../escape" if mode=="traversal" else m["files"][0]["path"])
                if mode=="symlink":
                    item.type=tarfile.SYMTYPE; item.linkname="../escape"
                    tar.addfile(item)
                else:
                    item.size=1; tar.addfile(item,io.BytesIO(b"x"))
            changed=json.loads((self.out/"manifest.json").read_bytes())
            changed["archive"].update(size=malicious.stat().st_size,sha256=hashlib.sha256(malicious.read_bytes()).hexdigest())
            manifest=self.root.parent/(mode+".json")
            manifest.write_text(json.dumps(changed,sort_keys=True,separators=(",",":"))+"\n")
            private,_,ledger,args=fixture(mode,manifest,malicious)
            run(args,False)
            self.assertEqual("rejected",json.loads(ledger.read_text())["status"])
            self.assertFalse((private/"staging/escape").exists())
            run(args,False)

        # URL allowlist does not accept credentials, arbitrary origins or non-HTTPS.
        code="require $argv[1]; foreach (array_slice($argv,2) as $u) echo allowedDownloadUrl($u)?'1':'0';"
        urls=["https://github.com/example","https://release-assets.githubusercontent.com/example",
              "http://github.com/example","https://github.com.evil.invalid/example",
              "https://user@github.com/example","https://github.com:444/example"]
        r=subprocess.run([php,"-r",code,str(deploy/"fetch-release.php")]+urls,capture_output=True,text=True)
        self.assertEqual(0,r.returncode,r.stderr)
        self.assertEqual("110000",r.stdout)


if __name__ == "__main__":
    unittest.main()
