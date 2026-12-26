#!/usr/bin/env python3
"""Review a tag runtime in a trusted job; never extract or execute archive input."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path
import stat
import tarfile

spec = importlib.util.spec_from_file_location("packager", Path(__file__).with_name("deploy-tag-package.py"))
P = importlib.util.module_from_spec(spec)
spec.loader.exec_module(P)


def need(value):
    if not value:
        raise ValueError("runtime package rejected")


def verify(repo, directory, tag, sha):
    need(P.TAG.fullmatch(tag) and ".." not in tag and not tag.endswith(".lock") and P.SHA.fullmatch(sha))
    need(P.git(repo, "rev-parse", "--verify", "refs/tags/" + tag + "^{commit}").decode().strip() == sha)
    need({p.name for p in directory.iterdir()} == {"manifest.json", "runtime.tar.gz"})
    manifest, archive = directory / "manifest.json", directory / "runtime.tar.gz"
    for path, limit in [(manifest, 24*1024**2), (archive, P.MAX_ARCHIVE)]:
        s = path.lstat()
        need(stat.S_ISREG(s.st_mode) and s.st_nlink == 1 and 0 < s.st_size <= limit)
    raw = manifest.read_bytes()
    m = json.loads(raw)
    need(raw == P.json_bytes(m) and set(m) == {"schema","tag","commit","archive","composer_lock_sha256","npm_lock_sha256","files"})
    need(type(m["schema"]) is int and m["schema"] == 1 and m["tag"] == tag and m["commit"] == sha)
    a = m["archive"]
    with archive.open("rb") as f:
        need(set(a) == {"name","size","sha256","expanded_size"} and a["name"] == archive.name
             and type(a["size"]) is int and a["size"] == archive.stat().st_size
             and a["sha256"] == hashlib.file_digest(f, "sha256").hexdigest())
    tree = P.tracked_tree(repo, sha)
    source = {p for p in tree if P.source_allowed(p)}
    entries = m["files"]
    need(isinstance(entries, list) and 0 < len(entries) <= P.MAX_FILES)
    names = [f["path"] for f in entries]
    need(names == sorted(set(names)) and source <= set(names)
         and set(P.POLICY["required_runtime"] + P.POLICY["source_files"] + P.POLICY["build_required"]) <= set(names))
    need(not set(tree).intersection(P.POLICY["build_required"] + P.POLICY["build_optional"]))
    for lock, field in [("composer.lock","composer_lock_sha256"),("package-lock.json","npm_lock_sha256")]:
        need(m[field] == P.sha256(P.git(repo,"show",sha+":"+lock)))
    total = 0
    installed = None
    with tarfile.open(archive,"r|gz") as tar:
        for entry, member in zip(entries,tar,strict=True):
            path = entry["path"]
            need(set(entry) == {"path","size","sha256","mode"} and P.managed(path)
                 and (path in source or P.under(path,"vendor") or path in P.POLICY["build_required"] + P.POLICY["build_optional"]))
            need(type(entry["size"]) is int and 0 <= entry["size"] <= P.MAX_FILE
                 and member.isfile() and member.name == path and member.size == entry["size"]
                 and entry["mode"] in ("0644","0755") and member.mode == int(entry["mode"],8)
                 and not member.pax_headers and member.uid == member.gid == member.mtime == 0)
            total += member.size
            need(total <= P.MAX_TOTAL)
            data = tar.extractfile(member).read()
            need(len(data) == member.size and P.sha256(data) == entry["sha256"])
            if path in source:
                mode, kind, blob = tree[path]
                need(kind == "blob" and mode == "100"+entry["mode"][1:]
                     and hashlib.sha1(b"blob "+str(len(data)).encode()+b"\0"+data).hexdigest() == blob)
            if path == "vendor/composer/installed.json":
                installed = json.loads(data)
            if path == "public/mix-manifest.json":
                mix = json.loads(data)
                import re
                need(set(mix) == {"/js/app.js","/css/app.css"} and all(isinstance(v,str)
                     and re.fullmatch(re.escape(k)+r"(?:\?id=[a-fA-F0-9]+)?",v) for k,v in mix.items()))
    need(type(a["expanded_size"]) is int and a["expanded_size"] == total)
    locked = json.loads(P.git(repo,"show",sha+":composer.lock"))
    need(installed is not None and installed.get("dev") is False
         and {p["name"]:p["version"] for p in installed["packages"]} == {p["name"]:p["version"] for p in locked["packages"]})
    return P.sha256(raw)


if __name__ == "__main__":
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument("--repo",type=Path,required=True)
    p.add_argument("--package",type=Path,required=True)
    p.add_argument("--tag",required=True)
    p.add_argument("--sha",required=True)
    a=p.parse_args()
    try:
        print(verify(a.repo,a.package,a.tag,a.sha))
    except Exception:
        p.exit(1,"Release package rejected.\n")
