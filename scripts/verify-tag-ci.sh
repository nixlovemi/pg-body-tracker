#!/usr/bin/env bash
# Run only from trusted main control checkout. No target checkout or scripts.
set -euo pipefail
set +x
[[ $# == 1 ]]
TAG=$1
[[ "$TAG" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$ && "$TAG" != *..* && "$TAG" != *.lock && "$TAG" != fixture-* ]]
git fetch --no-tags origin refs/heads/main:refs/remotes/origin/main >&2
# Reject moved tags rather than silently replacing a local ref.
git fetch origin "refs/tags/$TAG:refs/tags/$TAG" >&2
SHA=$(git rev-parse --verify "refs/tags/$TAG^{commit}")
[[ "$SHA" =~ ^[a-f0-9]{40}$ ]]
git merge-base --is-ancestor "$SHA" refs/remotes/origin/main
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
git show "$SHA:.github/workflows/ci-tests.yml" > "$tmp/tag-ci.yml"
cmp -s .github/workflows/ci-tests.yml "$tmp/tag-ci.yml"
gh api "repos/nixlovemi/pg-body-tracker/actions/workflows/ci-tests.yml/runs?event=push&branch=main&head_sha=$SHA&per_page=100" > "$tmp/runs.json"
read -r RUN ATTEMPT < <(python3 scripts/verify-deploy-ci.py --sha "$SHA" --runs "$tmp/runs.json")
gh api "repos/nixlovemi/pg-body-tracker/actions/runs/$RUN/attempts/$ATTEMPT/jobs?per_page=100" > "$tmp/jobs.json"
python3 scripts/verify-deploy-ci.py --sha "$SHA" --runs "$tmp/runs.json" --jobs "$tmp/jobs.json" >&2
printf '%s\n' "$SHA"
