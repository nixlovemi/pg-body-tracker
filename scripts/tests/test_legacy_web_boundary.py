"""Container-only Apache/PHP integration for candidate rules, never production."""
import http.client
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
import uuid

RULES = Path(__file__).resolve().parents[1] / "deploy"

class LegacyWebBoundary(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if os.environ.get("PG_TEST_APACHE") != "1":
            raise unittest.SkipTest("disposable Apache container required (PG_TEST_APACHE=1)")
        cls.temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(cls.temp.cleanup)
        root = Path(cls.temp.name)
        root.chmod(0o755)
        cls.root = root
        cls.marker = "synthetic-private-canary-never-public"
        def write(path, data):
            p = root / path
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_text(data)
        for p in [".env", ".git/config", "app/canary.txt", "vendor/canary.txt",
                  "storage/logs/canary.txt", "storage/app/protected.txt", "scripts/canary.php",
                  "composer.lock", "snapshot.sql", "backup-dir/canary.txt",
                  "public/.hidden", "public/uploads/probe.php", "public/demo/index.php",
                  "public/uploads/probe.php.jpg"]:
            write(p, cls.marker)
        # Child rewrite rules must not override the root protection.
        write("vendor/.htaccess", "RewriteEngine On\nRewriteRule ^ - [L]\n")
        write("backup-dir/.htaccess", "RewriteEngine On\nRewriteRule ^ - [L]\n")
        write(".well-known/acme-challenge/abc_123", "synthetic-acme")
        write("public/css/site.css", "public-css")
        write("public/sitemap.xml", "<urlset/>")
        write("storage/app/public/logo.txt", "public-logo")
        (root / "public/storage").symlink_to("../storage/app/public", target_is_directory=True)
        write("public/index.php", """<?php
header('Content-Type: application/json');
echo json_encode(['uri'=>$_SERVER['REQUEST_URI'], 'method'=>$_SERVER['REQUEST_METHOD'],
 'query'=>$_GET['q'] ?? null, 'authorization'=>($_SERVER['HTTP_AUTHORIZATION'] ?? '')==='Bearer synthetic']);
""")
        write(".htaccess", (RULES / "legacy-root.htaccess").read_text())
        write("public/.htaccess", (RULES / "legacy-public.htaccess").read_text())
        cls.name = "pgbt-web-" + uuid.uuid4().hex[:12]
        cls.addClassCleanup(lambda: subprocess.run(["docker", "rm", "-f", cls.name], capture_output=True))
        config = "<Directory /var/www/html>\nAllowOverride All\nOptions FollowSymLinks\nRequire all granted\n</Directory>\n"
        write("apache-test.conf", config)
        # Config lives inside fixture only for mounting; explicitly check it cannot be served.
        subprocess.run(["docker", "run", "-d", "--name", cls.name, "-p", "127.0.0.1::80",
                        "-v", str(root)+":/var/www/html:ro",
                        "-v", str(root/"apache-test.conf")+":/etc/apache2/conf-enabled/pgbt-test.conf:ro",
                        "php:8.3-apache", "bash", "-c", "a2enmod rewrite && apache2-foreground"], check=True, capture_output=True)
        port = subprocess.check_output(["docker","port",cls.name,"80/tcp"], text=True).strip().rsplit(":",1)[1]
        cls.port = int(port)
        for _ in range(40):
            try:
                status, _, _ = cls.request("/")
                if status == 200:
                    return
            except (OSError, http.client.HTTPException):
                pass
            time.sleep(.5)
        logs = subprocess.run(["docker","logs",cls.name], capture_output=True, text=True)
        raise RuntimeError("synthetic Apache failed to start: " + logs.stderr[-2500:])

    @classmethod
    def request(cls, path, method="GET", headers=None, follow=0):
        c = http.client.HTTPConnection("127.0.0.1", cls.port, timeout=5)
        try:
            c.request(method, path, headers=headers or {})
            r = c.getresponse()
            return r.status, r.read(), dict(r.getheaders())
        finally:
            c.close()

    def test_public_routes_and_queries(self):
        for url in ["/", "/admin/login?q=abc", "/publicity?q=abc"]:
            with self.subTest(url=url):
                status, body, _ = self.request(url)
                self.assertEqual(200, status)
                self.assertEqual(url, json.loads(body)["uri"])
                if "q=" in url:
                    self.assertEqual("abc", json.loads(body)["query"])

    def test_post_and_authorization(self):
        status, body, _ = self.request("/admin/doLogin?q=ok", "POST", {"Authorization":"Bearer synthetic"})
        self.assertEqual(200, status)
        obj = json.loads(body)
        self.assertEqual("POST", obj["method"])
        self.assertTrue(obj["authorization"])
        self.assertEqual("ok", obj["query"])

    def test_public_assets_and_storage_link(self):
        for url, content in [("/css/site.css",b"public-css"), ("/public/css/site.css",b"public-css"),
                             ("/sitemap.xml",b"<urlset/>"), ("/storage/logo.txt",b"public-logo")]:
            with self.subTest(url=url):
                status, body, _ = self.request(url)
                self.assertEqual(200, status)
                self.assertEqual(content, body)

    def test_acme(self):
        status, body, _ = self.request("/.well-known/acme-challenge/abc_123")
        self.assertEqual(200, status)
        self.assertEqual(b"synthetic-acme", body)

    def test_private_paths_explicitly_denied(self):
        for url in ["/.env", "/%2eenv", "/.git/config", "/app/canary.txt", "/vendor/canary.txt",
                    "/storage/logs/canary.txt", "/storage/app/protected.txt", "/scripts/canary.php",
                    "/composer.lock", "/public/.hidden", "/public/uploads/probe.php",
                    "/uploads/probe.php.jpg", "/demo/index.php"]:
            with self.subTest(url=url):
                status, body, _ = self.request(url)
                self.assertIn(status, (403,404))
                self.assertNotIn(self.marker.encode(), body)

    def test_unknown_root_resources_not_served(self):
        for url in ["/snapshot.sql", "/backup-dir/canary.txt", "/apache-test.conf"]:
            with self.subTest(url=url):
                status, body, _ = self.request(url)
                self.assertIn(status,(200,403,404))
                self.assertNotIn(self.marker.encode(), body)
                self.assertNotIn(b"AllowOverride All", body)
                if status == 200:
                    self.assertEqual(url, json.loads(body)["uri"])

    def test_maintenance_blocks_front_controller_static_and_post(self):
        marker=self.root/".pgbt-maintenance"
        marker.write_text("synthetic maintenance")
        try:
            for path,method in [("/","GET"),("/public/index.php","GET"),("/css/site.css","GET"),
                                ("/public/css/site.css","GET"),("/admin/doLogin","POST"),
                                ("/storage/logo.txt","GET"),("/.env","GET")]:
                with self.subTest(path=path):
                    status,body,_=self.request(path,method)
                    self.assertEqual(503,status)
                    self.assertNotIn(self.marker.encode(),body)
                    self.assertNotIn(b"synthetic maintenance",body)
            self.assertEqual(200,self.request("/.well-known/acme-challenge/abc_123")[0])
        finally:
            marker.unlink()
        self.assertEqual(200,self.request("/")[0])

    def test_directory_listing_denied(self):
        status, body, _ = self.request("/public/css/")
        self.assertEqual(403, status)
        self.assertNotIn(b"Index of", body)

if __name__ == "__main__":
    unittest.main()
