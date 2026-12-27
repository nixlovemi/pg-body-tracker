#!/usr/bin/env python3
"""CI only: seal a verified runtime package from a pinned, tagged checkout.

Never reads an FTP installation. Composer/npm build inputs must be prepared in the
isolated checkout beforehand; no download, publish, SSH, or server mutation here.
"""
import argparse
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tarfile
import tempfile

POLICY = json.loads((Path(__file__).resolve().parent / "deploy/runtime-policy.json").read_text())
MAX_FILE = 128 * 1024**2
MAX_TOTAL = 1024**3
MAX_ARCHIVE = 256 * 1024**2
MAX_FILES = 60000
TAG = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,79}\Z")
SHA = re.compile(r"[0-9a-f]{40}\Z")
SAFE = re.compile(r"[A-Za-z0-9_./+@ -]+\Z")


def under(path, prefix):
    return path == prefix or path.startswith(prefix + "/")


def protected(path):
    return (path in POLICY["protected_files"]
            or any(under(path, p) for p in POLICY["protected_prefixes"])
            or any(c.startswith(".env") or c in {".git", ".htaccess", ".htpasswd"}
                   for c in path.split("/")))


def valid_path(path):
    return bool(SAFE.fullmatch(path)) and not path.startswith("/") and all(
        c not in {"", ".", ".."} for c in path.split("/"))


def source_allowed(path):
    return (not protected(path) and not any(c.startswith(".") for c in path.split("/"))
            and (path in POLICY["source_files"] or re.fullmatch(POLICY["cron_entrypoint_pattern"], path)
                 or any(under(path, p) for p in POLICY["source_prefixes"])))


def managed(path):
    return valid_path(path) and not protected(path) and (
        source_allowed(path) or under(path, "vendor")
        or path in POLICY["build_required"] + POLICY["build_optional"])


def git(root, *args):
    return subprocess.check_output(["git", "-C", str(root), *args], stderr=subprocess.DEVNULL)


def read_regular(root, name):
    """Reject symlinks anywhere along the selected path and nonregular/hardlinked files."""
    if not valid_path(name):
        raise ValueError("unsafe package path")
    p = root
    for component in name.split("/"):
        p /= component
        st = p.lstat()
        if stat.S_ISLNK(st.st_mode):
            raise ValueError("symlink in package input")
    if not stat.S_ISREG(st.st_mode) or st.st_nlink != 1 or st.st_size > MAX_FILE:
        raise ValueError("unsupported or oversized package input")
    data = p.read_bytes()
    if len(data) != st.st_size:
        raise ValueError("package input changed while reading")
    return data, 0o755 if st.st_mode & 0o111 else 0o644


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def json_bytes(value):
    return (json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=True) + "\n").encode()


def tracked_tree(root, commit):
    result = {}
    for row in git(root, "ls-tree", "-r", "-z", commit).split(b"\x00"):
        if not row:
            continue
        spec, path = row.split(b"\t", 1)
        mode, kind, blob = spec.decode().split()
        name = path.decode("utf-8", "strict")
        if name in result:
            raise ValueError("duplicate tracked path")
        result[name] = (mode, kind, blob)
    return result


def checked_tracked(root, tree, path):
    mode, kind, blob = tree[path]
    if kind != "blob" or mode not in {"100644", "100755"}:
        raise ValueError("tracked entry is not a regular file")
    data, _ = read_regular(root, path)
    git_blob = hashlib.sha1(b"blob " + str(len(data)).encode() + b"\0" + data).hexdigest()
    if git_blob != blob:
        raise ValueError("tracked source differs from tagged commit")
    return data, (0o755 if mode == "100755" else 0o644)


def walk_regular(root, parent):
    p = root / parent
    if p.is_symlink() or not p.is_dir():
        raise ValueError("missing or symlinked generated directory")
    for directory, dirs, files in os.walk(p, followlinks=False):
        for d in dirs:
            if (Path(directory) / d).is_symlink():
                raise ValueError("symlink in generated tree")
        for f in files:
            yield (Path(directory) / f).relative_to(root).as_posix()


def build_inputs(root, tag, commit):
    if not TAG.fullmatch(tag) or ".." in tag or tag.endswith(".lock") or not SHA.fullmatch(commit):
        raise ValueError("invalid tag or SHA")
    if git(root, "rev-parse", "--verify", "refs/tags/" + tag + "^{commit}").decode().strip() != commit:
        raise ValueError("tag does not resolve to supplied SHA")
    if git(root, "rev-parse", "HEAD").decode().strip() != commit:
        raise ValueError("checkout does not match tag")
    tree = tracked_tree(root, commit)
    for lock in ("composer.lock", "package-lock.json", "package.json"):
        if lock not in tree:
            raise ValueError("missing tracked dependency lock or package input")
    npm_lock, _ = checked_tracked(root, tree, "package-lock.json")
    checked_tracked(root, tree, "package.json")
    composer_lock, _ = checked_tracked(root, tree, "composer.lock")
    expected_packages = {p["name"]: p["version"] for p in json.loads(composer_lock)["packages"]}
    composer_installed, _ = read_regular(root, "vendor/composer/installed.json")
    installed = json.loads(composer_installed)
    actual_packages = {p["name"]: p["version"] for p in installed["packages"]}
    if installed.get("dev") is not False or actual_packages != expected_packages:
        raise ValueError("vendor is not the exact production composer.lock package set")
    all_paths = {}
    for name in sorted(tree):
        if source_allowed(name):
            if not valid_path(name):
                raise ValueError("unsafe tracked runtime filename")
            all_paths[name] = "source"
        elif name in POLICY["build_required"] + POLICY["build_optional"]:
            # Generated bytes must not silently replace tracked code.
            raise ValueError("generated build path is tracked; review policy")
    for name in walk_regular(root, "vendor"):
        if not managed(name) or name in all_paths:
            raise ValueError("unexpected protected/unsafe vendor path")
        all_paths[name] = "generated"
    for name in POLICY["build_required"]:
        all_paths[name] = "generated"
    for name in POLICY["build_optional"]:
        if os.path.lexists(root / name):
            all_paths[name] = "generated"
    for prefix in ("public/js", "public/css"):
        for name in walk_regular(root, prefix):
            if name not in all_paths:
                raise ValueError("unreviewed generated asset")
    mix_data, _ = read_regular(root, "public/mix-manifest.json")
    mix = json.loads(mix_data)
    if set(mix) != {"/js/app.js", "/css/app.css"} or any(
            not isinstance(v, str) or not re.fullmatch(re.escape(k) + r"(?:\?id=[a-fA-F0-9]+)?", v)
            for k, v in mix.items()):
        raise ValueError("unexpected Mix manifest")
    if not set(POLICY["required_runtime"] + POLICY["source_files"]) <= set(all_paths):
        raise ValueError("required runtime input absent")
    if len(all_paths) > MAX_FILES:
        raise ValueError("too many package files")
    return tree, all_paths, sha256(composer_lock), sha256(npm_lock)


def package(root, out, tag, commit):
    root = root.resolve(strict=True)
    out = out.resolve()
    if out == root or root in out.parents:
        raise ValueError("output must be outside checkout")
    if out.exists() and (not out.is_dir() or any(out.iterdir())):
        raise ValueError("output directory must be empty")
    tree, paths, composer_hash, npm_hash = build_inputs(root, tag, commit)
    out.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix=".package-", dir=out) as temp:
        temp = Path(temp)
        archive = temp / "runtime.tar.gz"
        entries = []
        total = 0
        with archive.open("wb") as raw, gzip.GzipFile(filename="", mode="wb", fileobj=raw, mtime=0) as gz, \
                tarfile.open(fileobj=gz, mode="w", format=tarfile.USTAR_FORMAT) as tar:
            import io
            for name in sorted(paths):
                data, mode = (checked_tracked(root, tree, name) if paths[name] == "source"
                              else read_regular(root, name))
                total += len(data)
                if total > MAX_TOTAL:
                    raise ValueError("expanded package exceeds limit")
                info = tarfile.TarInfo(name)
                info.size, info.mode, info.mtime = len(data), mode, 0
                info.uid = info.gid = 0
                info.uname = info.gname = ""
                tar.addfile(info, io.BytesIO(data))
                entries.append({"path": name, "size": len(data), "sha256": sha256(data), "mode": format(mode, "04o")})
        compressed = archive.stat().st_size
        if compressed > MAX_ARCHIVE:
            raise ValueError("compressed package exceeds limit")
        with archive.open("rb") as f:
            archive_hash = hashlib.file_digest(f, "sha256").hexdigest()
        manifest = {"schema": 1, "tag": tag, "commit": commit, "archive": {
            "name": "runtime.tar.gz", "size": compressed, "sha256": archive_hash,
            "expanded_size": total}, "composer_lock_sha256": composer_hash,
            "npm_lock_sha256": npm_hash, "files": entries}
        # Verify tar member order, properties and actual bytes against the inventory.
        with tarfile.open(archive, "r:gz") as tar:
            for entry, member in zip(entries, tar, strict=True):
                if (not member.isfile() or member.name != entry["path"] or member.size != entry["size"]
                        or member.mode != int(entry["mode"], 8)
                        or sha256(tar.extractfile(member).read()) != entry["sha256"]):
                    raise ValueError("archive self-verification failed")
        (temp / "manifest.json").write_bytes(json_bytes(manifest))
        archive.rename(out / archive.name)
        (temp / "manifest.json").rename(out / "manifest.json")
    return len(entries), total, compressed


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--checkout", type=Path, required=True)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--tag", required=True)
    parser.add_argument("--sha", required=True)
    args = parser.parse_args()
    try:
        files, expanded, compressed = package(args.checkout, args.out, args.tag, args.sha)
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError, tarfile.TarError) as e:
        # Never echo filenames, file contents, or secrets from malformed input.
        print("Package rejected (" + type(e).__name__ + ").", file=sys.stderr)
        return 1
    print(f"Runtime package verified: {files} files, {expanded} expanded bytes, {compressed} compressed bytes")
    return 0


if __name__ == "__main__":
    sys.exit(main())
