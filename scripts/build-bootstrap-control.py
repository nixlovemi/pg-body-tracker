#!/usr/bin/env python3
"""Create a fresh private-upload bundle of reviewed controller files, never runtime or secrets."""
import argparse
import hashlib
from pathlib import Path
import re


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--out", type=Path, required=True)
    args = p.parse_args()
    scripts = Path(__file__).resolve().parent
    deploy = scripts / "deploy"
    # Keep the installer and packager on exactly the same closed inventory.
    match = re.search(r"^files=\(([^)]+)\)$", (deploy / "bootstrap-host.sh").read_text(), re.M)
    if not match:
        p.error("missing control inventory")
    names = sorted(match[1].split())
    if len(names) != len(set(names)) or not all(re.fullmatch(r"[a-z0-9.-]+", n) for n in names):
        p.error("invalid control inventory")
    args.out.mkdir(mode=0o700)
    lines = []
    for name in names:
        src = scripts / name if name == "migration-schema-audit.sql" else deploy / name
        if src.is_symlink() or not src.is_file():
            p.error("invalid controller source")
        data = src.read_bytes()
        target = args.out / name
        with target.open("xb") as f:
            f.write(data)
        target.chmod(0o600)
        lines.append(f"{hashlib.sha256(data).hexdigest()}  {name}\n")
    manifest = "".join(lines).encode("ascii")
    target = args.out / "control.sha256"
    with target.open("xb") as f:
        f.write(manifest)
    target.chmod(0o600)
    print(hashlib.sha256(manifest).hexdigest())


if __name__ == "__main__":
    main()
