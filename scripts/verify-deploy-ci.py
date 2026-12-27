#!/usr/bin/env python3
"""Fail-closed CI gate for an existing tag; offline JSON inputs, never publish."""
import argparse
import json
import re
from pathlib import Path

REPOSITORY = "nixlovemi/pg-body-tracker"
REPO_ID = 895239201
WORKFLOW_ID = 283110735
WORKFLOW_PATH = ".github/workflows/ci-tests.yml"
REQUIRED_JOBS = {"PHPUnit", "MariaDB 10.6 / PHP 8.3", "Legacy web boundary (Apache/PHP)",
                 "Runtime package preview (no publication)"}


def require(ok):
    if not ok:
        raise ValueError("CI gate rejected")


def read(path):
    require(path.is_file() and path.stat().st_size <= 8 * 1024**2)
    return json.loads(path.read_text())


def choose_run(payload, sha):
    require(isinstance(sha, str) and re.fullmatch(r"[a-f0-9]{40}", sha))
    runs = payload["workflow_runs"]
    require(isinstance(runs, list) and 1 <= len(runs) <= 100 and payload["total_count"] == len(runs))
    # Query must be an exact workflow/branch/push/SHA filter; reject unexpected rows.
    for r in runs:
        require(r["workflow_id"] == WORKFLOW_ID and r["path"] == WORKFLOW_PATH and
                r["event"] == "push" and r["head_branch"] == "main" and r["head_sha"] == sha and
                r["repository"]["id"] == REPO_ID and r["repository"]["full_name"] == REPOSITORY and
                r["head_repository"]["id"] == REPO_ID and type(r["id"]) is int and r["id"] > 0 and
                type(r["run_attempt"]) is int and r["run_attempt"] > 0 and type(r["run_number"]) is int)
    require(len({r["id"] for r in runs}) == len(runs))
    latest = max(runs, key=lambda r: r["run_number"])
    require(sum(r["run_number"] == latest["run_number"] for r in runs) == 1)
    require(latest["status"] == "completed" and latest["conclusion"] == "success")
    return latest["id"], latest["run_attempt"]


def verify_jobs(payload, sha, run, attempt):
    jobs = payload["jobs"]
    require(isinstance(jobs, list) and payload["total_count"] == len(jobs) == len(REQUIRED_JOBS))
    require({j["name"] for j in jobs} == REQUIRED_JOBS)
    for j in jobs:
        require(j["run_id"] == run and j["run_attempt"] == attempt and j["head_sha"] == sha and
                j["status"] == "completed" and j["conclusion"] == "success")
        # Reject skipped/cancelled individual named mandatory validation steps.
        needed = {
            "PHPUnit": {"Reset and run migrations", "Run tests"},
            "MariaDB 10.6 / PHP 8.3": {"Reset and run migrations", "Capture reference schema and verify audit tooling", "Run tests"},
            "Legacy web boundary (Apache/PHP)": {"Test candidate rules against synthetic fixtures"},
            "Runtime package preview (no publication)": {"Build from lock", "Install locked production dependencies",
                "Seal and verify full runtime in disposable CI workspace"},
        }[j["name"]]
        steps = j["steps"]
        for name in needed:
            matched = [s for s in steps if s["name"] == name]
            require(len(matched) == 1 and matched[0]["status"] == "completed" and matched[0]["conclusion"] == "success")


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--sha", required=True)
    p.add_argument("--runs", type=Path, required=True)
    p.add_argument("--jobs", type=Path)
    args = p.parse_args()
    try:
        run, attempt = choose_run(read(args.runs), args.sha)
        if args.jobs:
            verify_jobs(read(args.jobs), args.sha, run, attempt)
        print(f"{run} {attempt}")
    except (ValueError, KeyError, TypeError, OSError):
        p.exit(1, "CI gate rejected; inspect the exact commit's main push CI.\n")


if __name__ == "__main__":
    main()
