"""Stable shared-lock cron admission on a disposable filesystem."""
import fcntl
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time
import unittest

GUARD = Path(__file__).resolve().parents[1] / "deploy/cron-guard.sh"

class CronGuardTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        root = Path(self.temp.name)
        self.private = root / "private"
        self.private.mkdir(mode=0o700)
        for d in ("state","control"):
            (self.private/d).mkdir(mode=0o700)
        self.guard = self.private/"control/cron-guard.sh"
        shutil.copyfile(GUARD,self.guard)
        self.lock = self.private/"state/application.lock"
        self.lock.touch(mode=0o600)
        self.pause = self.private/"state/application.pause"
        self.app = root/"app"
        (self.app/"scripts/cron").mkdir(parents=True)
        self.marker = root/"ran"
        # An interpreter fixture executes the test job with inherited descriptor;
        # real PHP test below verifies the actual hosting process behavior.
        self.interpreter = root/"interpreter"
        self.interpreter.write_text('#!/bin/bash\nexec /bin/bash "$@"\n')
        self.interpreter.chmod(0o700)
        self.task = "scripts/cron/future-job.php"
        (self.app/self.task).write_text('printf "%s" "$1" > "$2"\n')
        self.args = ["bash",str(self.guard),str(self.app),str(self.interpreter),self.task,"hello",str(self.marker)]
    def run_guard(self):
        return subprocess.run(self.args,capture_output=True,text=True)
    def test_arbitrary_future_job(self):
        self.assertEqual(0,self.run_guard().returncode)
        self.assertEqual("hello",self.marker.read_text())
    def test_pause_blocks_before_loading_script(self):
        self.pause.touch()
        (self.app/self.task).unlink()
        self.assertEqual(0,self.run_guard().returncode)
        self.assertFalse(self.marker.exists())
    def test_exclusive_deploy_lock_skips(self):
        with self.lock.open("rb") as f:
            fcntl.flock(f,fcntl.LOCK_EX)
            self.assertEqual(0,self.run_guard().returncode)
        self.assertFalse(self.marker.exists())
    def test_missing_lock_fails_closed_without_creating_it(self):
        self.lock.unlink()
        self.assertNotEqual(0,self.run_guard().returncode)
        self.assertFalse(self.lock.exists())
    def test_symlink_job_rejected(self):
        p=self.app/self.task
        p.unlink()
        p.symlink_to(self.interpreter)
        self.assertNotEqual(0,self.run_guard().returncode)
    def test_symlink_lock_rejected(self):
        self.lock.rename(self.lock.with_suffix(".old"))
        self.lock.symlink_to(self.lock.with_suffix(".old"))
        self.assertNotEqual(0,self.run_guard().returncode)
    def test_invalid_entrypoint_rejected(self):
        self.args[4]="scripts/deploy/plan-ftp-overlay.php"
        self.assertNotEqual(0,self.run_guard().returncode)
    def test_laravel_scheduler_callbacks_without_proc_open(self):
        php=shutil.which("php")
        root=GUARD.parents[2]
        phpunit=root/"vendor/bin/phpunit"
        if not php or not phpunit.is_file():
            if os.environ.get("REQUIRE_REAL_PHP") == "1":
                self.fail("PHP and installed Laravel dependencies required")
            self.skipTest("PHP or Composer dependencies unavailable")
        result=subprocess.run([php,"-d","disable_functions=proc_open",str(phpunit),
            "tests/Feature/Scheduling/ProductionSchedulerTest.php"],
            cwd=root,capture_output=True,text=True,timeout=60)
        self.assertEqual(0,result.returncode,result.stdout+result.stderr)

    def test_real_php_holds_shared_lock_until_exit(self):
        php=shutil.which("php")
        if not php:
            if os.environ.get("REQUIRE_REAL_PHP") == "1": self.fail("PHP required")
            self.skipTest("PHP unavailable")
        (self.app/self.task).write_text('<?php file_put_contents($argv[2], "started"); usleep(1500000);')
        self.args[3]=php
        p=subprocess.Popen(self.args,stdout=subprocess.DEVNULL,stderr=subprocess.PIPE)
        try:
            for _ in range(100):
                if self.marker.exists(): break
                if p.poll() is not None: self.fail(p.stderr.read().decode())
                time.sleep(.02)
            self.assertTrue(self.marker.exists())
            with self.lock.open("rb") as f:
                with self.assertRaises(BlockingIOError):
                    fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
                self.pause.touch()
                self.assertEqual(0,self.run_guard().returncode)
                self.assertEqual(0,p.wait(timeout=5))
                fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
        finally:
            if p.poll() is None: p.kill(); p.wait()
            p.stderr.close()

if __name__=="__main__": unittest.main()
