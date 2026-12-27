"""Offline tests for the publication boundary and the incident-specific recovery."""
import copy
import hashlib
import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

SPEC = importlib.util.spec_from_file_location(
    "publication", Path(__file__).resolve().parents[1] / "verify-release-publication.py"
)
P = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(P)


class ReleasePublicationTest(unittest.TestCase):
    def setUp(self):
        t = tempfile.TemporaryDirectory()
        self.addCleanup(t.cleanup)
        self.package = Path(t.name)
        self.files = {"manifest.json": b"manifest", "runtime.tar.gz": b"runtime"}
        for name, data in self.files.items():
            (self.package / name).write_bytes(data)
        self.draft = {
            "databaseId": 42, "tagName": "v1", "isDraft": True, "isPrerelease": False,
            "assets": [
                {"id": str(i), "name": name, "size": len(data), "state": "uploaded",
                 "url": "draft", "downloadCount": 0}
                for i, (name, data) in enumerate(self.files.items(), 1)
            ],
        }
        self.published = copy.deepcopy(self.draft)
        self.published["isDraft"] = False

    def snapshot(self, release, draft=False):
        return P.stable_snapshot(release, "v1", draft, self.package)

    def recovery_metadata(self):
        return dict(id=P.RELEASE_ID, tag_name=P.TAG, draft=False, prerelease=False,
                    assets=[dict(id=aid, name=name, size=size, digest="sha256:" + digest,
                                 state="uploaded", download_count=2)
                            for name, (aid, size, digest) in P.ASSETS.items()])

    def test_publication_ignores_only_non_identity_metadata(self):
        for a in self.published["assets"]:
            a.update(url="public", downloadCount=7, updatedAt="later")
        self.published["assets"].reverse()
        self.assertEqual(self.snapshot(self.draft, True), self.snapshot(self.published))
        self.assertNotEqual(self.draft["assets"], self.published["assets"])

    def test_release_id_and_asset_id_changes_detected(self):
        before = self.snapshot(self.draft, True)
        self.published["databaseId"] = 43
        self.assertNotEqual(before, self.snapshot(self.published))
        self.published["databaseId"] = 42
        self.published["assets"][0]["id"] = "replacement"
        self.assertNotEqual(before, self.snapshot(self.published))

    def test_bad_metadata_fails_closed(self):
        for field, value in [("tagName", "wrong"), ("isDraft", True),
                             ("isPrerelease", True), ("databaseId", None)]:
            with self.subTest(field=field):
                with self.assertRaises(ValueError):
                    self.snapshot(dict(self.published, **{field: value}))
        for field, value in [("name", "extra"), ("size", 99), ("id", ""),
                             ("state", "new")]:
            with self.subTest(field=field):
                bad = copy.deepcopy(self.published)
                bad["assets"][0][field] = value
                with self.assertRaises(ValueError):
                    self.snapshot(bad)
        for assets in [self.published["assets"][:1], self.published["assets"] * 2,
                       [self.published["assets"][0]] * 2]:
            with self.assertRaises(ValueError):
                self.snapshot(dict(self.published, assets=assets))

    def test_recovery_requires_exact_published_release_metadata(self):
        good = self.recovery_metadata()
        P.recovery_release(good)
        for field, value in [("id", 42), ("tag_name", "other"), ("draft", True), ("prerelease", True)]:
            with self.assertRaises(ValueError):
                P.recovery_release(dict(good, **{field: value}))
        for field, value in [("id", 42), ("name", "evil"), ("size", 42),
                             ("digest", "sha256:" + "0" * 64), ("state", "new")]:
            with self.subTest(field=field):
                bad = copy.deepcopy(good)
                bad["assets"][0][field] = value
                with self.assertRaises(ValueError):
                    P.recovery_release(bad)

    def test_recovery_pins_both_original_package_bytes_and_tag(self):
        assets = {n: (P.ASSETS[n][0], len(b), hashlib.sha256(b).hexdigest())
                  for n, b in self.files.items()}
        with patch.object(P, "ASSETS", assets):
            P.recovery_package(self.package, P.TAG, P.SHA)
            for tag, sha in [("other", P.SHA), (P.TAG, "0" * 40)]:
                with self.assertRaises(ValueError):
                    P.recovery_package(self.package, tag, sha)
            for name, data in self.files.items():
                path = self.package / name
                path.write_bytes(b"x" * len(data))
                with self.assertRaises(ValueError):
                    P.recovery_package(self.package, P.TAG, P.SHA)
                path.write_bytes(data)
            (self.package / "unexpected").touch()
            with self.assertRaises(ValueError):
                P.recovery_package(self.package, P.TAG, P.SHA)

    def test_recovery_rejects_missing_and_symlink_files(self):
        assets = {n: (P.ASSETS[n][0], len(b), hashlib.sha256(b).hexdigest())
                  for n, b in self.files.items()}
        with patch.object(P, "ASSETS", assets):
            p = self.package / "manifest.json"
            p.unlink()
            with self.assertRaises(ValueError):
                P.recovery_package(self.package, P.TAG, P.SHA)
            p.symlink_to("runtime.tar.gz")
            with self.assertRaises(ValueError):
                P.recovery_package(self.package, P.TAG, P.SHA)


if __name__ == "__main__":
    unittest.main()
