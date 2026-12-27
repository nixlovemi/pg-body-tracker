#!/usr/bin/env python3
"""Stable release identity and narrowly scoped recovery of the first publication."""
import argparse
import hashlib
import json
from pathlib import Path
import stat

TAG = "beta.4.2.0"
SHA = "e66091b41ffb7858dd09e6280e86731f98081977"
RELEASE_ID = 499079892
# Observed following successful byte comparisons in run 52041273791, attempt 1.
# Recovery also requires original immutable Actions artifact 17947768338.
ASSETS = {
    "manifest.json": (949778940, 1953701, "d628faadf442337962a74210667dd4efd5150a5245c2e18e467c9837e76dbaa1"),
    "runtime.tar.gz": (949778938, 116576066, "bb0bf8cb63873112d95daabe251160b7920e6561d5d47145f2de60ad34c560a9"),
}


def require(condition):
    if not condition:
        raise ValueError("release publication rejected")


def stable_snapshot(release, tag, draft, package):
    """The CLI's transient URLs, download counts and timestamps are not identity."""
    require(release["tagName"] == tag and release["isDraft"] is draft
            and release["isPrerelease"] is False)
    rid = release["databaseId"]
    require(type(rid) is int and rid > 0)
    assets = release["assets"]
    require(isinstance(assets, list) and len(assets) == 2
            and {a["name"] for a in assets} == set(ASSETS))
    ids = set()
    result = {}
    for a in assets:
        name, aid, size = a["name"], a["id"], a["size"]
        require(isinstance(aid, str) and bool(aid) and aid not in ids)
        require(type(size) is int and size == (package / name).stat().st_size and size > 0)
        require(a["state"] == "uploaded")
        ids.add(aid)
        result[name] = {"id": aid, "size": size}
    return {"release_id": rid, "tag": tag, "assets": result}


def recovery_package(package, tag, sha):
    require(tag == TAG and sha == SHA)
    require({p.name for p in package.iterdir()} == set(ASSETS))
    for name, (_, size, digest) in ASSETS.items():
        p = package / name
        s = p.lstat()
        require(stat.S_ISREG(s.st_mode) and s.st_nlink == 1 and s.st_size == size)
        with p.open("rb") as f:
            require(hashlib.file_digest(f, "sha256").hexdigest() == digest)


def recovery_release(release):
    require(type(release["id"]) is int and release["id"] == RELEASE_ID and release["tag_name"] == TAG
            and release["draft"] is False and release["prerelease"] is False)
    assets = release["assets"]
    require(isinstance(assets, list) and len(assets) == 2
            and {a["name"] for a in assets} == set(ASSETS))
    for a in assets:
        aid, size, digest = ASSETS[a["name"]]
        require(type(a["id"]) is int and a["id"] == aid and type(a["size"]) is int
                and a["size"] == size and a["digest"] == "sha256:" + digest
                and a["state"] == "uploaded")


def main():
    p = argparse.ArgumentParser(description=__doc__)
    sub = p.add_subparsers(dest="command", required=True)
    snap = sub.add_parser("snapshot")
    snap.add_argument("--release", type=Path, required=True)
    snap.add_argument("--tag", required=True)
    snap.add_argument("--package", type=Path, required=True)
    snap.add_argument("--phase", choices=["draft", "published"], required=True)
    pkg = sub.add_parser("recovery-package")
    pkg.add_argument("--package", type=Path, required=True)
    pkg.add_argument("--tag", required=True)
    pkg.add_argument("--sha", required=True)
    rec = sub.add_parser("recovery-release")
    rec.add_argument("--release", type=Path, required=True)
    a = p.parse_args()
    try:
        if a.command == "snapshot":
            print(json.dumps(stable_snapshot(json.loads(a.release.read_text()), a.tag,
                                             a.phase == "draft", a.package), sort_keys=True))
        elif a.command == "recovery-package":
            recovery_package(a.package, a.tag, a.sha)
        else:
            recovery_release(json.loads(a.release.read_text()))
    except Exception:
        p.exit(1, "Release publication validation failed.\n")


if __name__ == "__main__":
    main()
