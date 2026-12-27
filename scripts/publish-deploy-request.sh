#!/usr/bin/env bash
# Trusted protected job only. Never execute target tag code.
set -euo pipefail
set +x
umask 077
fail() { echo 'Publication rejected; inspect release and request ref before retry.' >&2; exit 1; }
[[ $# == 4 && "${GITHUB_REPOSITORY:-}" == nixlovemi/pg-body-tracker && "${GITHUB_REF:-}" == refs/heads/main ]] || fail
TAG=$1 SHA=$2 SEQUENCE=$3 PACKAGE=$4
[[ "$TAG" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$ && "$TAG" != *..* && "$TAG" != *.lock && "$TAG" != fixture-* ]] || fail
[[ "$SHA" =~ ^[a-f0-9]{40}$ && "$SEQUENCE" =~ ^[1-9][0-9]{0,9}$ && "$SEQUENCE" -le 2147483647 ]] || fail
[[ "${PGBT_DEPLOY_PUBLICATION_ENABLED:-}" == true && "${PGBT_BACKUP_CONFIRMED:-}" == true ]] || fail
[[ "${PGBT_DEPLOY_STATUS_TOKEN:-}" =~ ^[a-f0-9]{64}$ && "${PGBT_DEPLOY_STATUS_URL:-}" == https://pgbodytracker.com.br/api/v1/deploy/status ]] || fail
[[ -n "${PGBT_DEPLOY_SIGNING_PRIVATE_KEY:-}" ]] || fail
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
printf '%s\n' "$PGBT_DEPLOY_SIGNING_PRIVATE_KEY" > "$tmp/key"
unset PGBT_DEPLOY_SIGNING_PRIVATE_KEY
openssl pkey -in "$tmp/key" -passin pass: -pubout > "$tmp/public.pem" 2>/dev/null || fail
[[ "$(bash scripts/verify-tag-ci.sh "$TAG")" == "$SHA" ]] || fail
python3 scripts/verify-release-package.py --repo . --package "$PACKAGE" --tag "$TAG" --sha "$SHA" >/dev/null
# The control ref must already exist; never initialize it implicitly.
ref=refs/heads/deploy-requests/production
git fetch --no-tags origin "$ref"
prev=$(git rev-parse FETCH_HEAD)
if [[ "$SEQUENCE" == 1 ]]; then
    [[ "$(git ls-tree --name-only "$prev")" == bootstrap.json ]] || fail
    [[ "$(git show "$prev:bootstrap.json")" == '{"schema":1,"sequence":0}' ]] || fail
else
    [[ "$(git ls-tree --name-only "$prev")" == $'request.json\nrequest.sig' ]] || fail
    git show "$prev:request.json" > "$tmp/previous.json"
    git show "$prev:request.sig" > "$tmp/previous.sig"
    openssl dgst -sha256 -verify "$tmp/public.pem" -signature "$tmp/previous.sig" "$tmp/previous.json" >/dev/null 2>&1 || fail
    python3 - "$tmp/previous.json" "$SEQUENCE" <<'PY'
import json,sys
r=json.load(open(sys.argv[1]))
assert r["schema"]==1 and r["repository"]=="nixlovemi/pg-body-tracker" and r["environment"]=="production"
assert r["approved"] is True and type(r["sequence"]) is int and r["sequence"]+1==int(sys.argv[2])
PY
    # No new request while the previous one remains unresolved on the server.
    python3 scripts/wait-deploy-status.py --request "$tmp/previous.json" --timeout 30
fi
# Draft first; --verify-tag never creates a tag. Existing releases are never
# overwritten/reused by this workflow. Partial publication needs manual review.
gh release create "$TAG" "$PACKAGE/manifest.json" "$PACKAGE/runtime.tar.gz" --repo nixlovemi/pg-body-tracker \
    --verify-tag --draft --title "$TAG" --notes "Verified runtime for $SHA" >/dev/null
gh release view "$TAG" --repo nixlovemi/pg-body-tracker --json tagName,isDraft,isPrerelease,assets > "$tmp/release.json"
python3 - "$tmp/release.json" "$TAG" "$PACKAGE" <<'PY'
import json,sys,pathlib
r=json.load(open(sys.argv[1])); p=pathlib.Path(sys.argv[3])
assert r["tagName"]==sys.argv[2] and r["isDraft"] is True and r["isPrerelease"] is False
assert len(r["assets"])==2 and {a["name"] for a in r["assets"]}=={"manifest.json","runtime.tar.gz"}
assert all(a["size"]==(p/a["name"]).stat().st_size for a in r["assets"])
PY
mkdir "$tmp/download"
gh release download "$TAG" --repo nixlovemi/pg-body-tracker --dir "$tmp/download" --pattern manifest.json --pattern runtime.tar.gz
cmp -s "$PACKAGE/manifest.json" "$tmp/download/manifest.json" || fail
cmp -s "$PACKAGE/runtime.tar.gz" "$tmp/download/runtime.tar.gz" || fail
[[ "$(bash scripts/verify-tag-ci.sh "$TAG")" == "$SHA" ]] || fail
gh release edit "$TAG" --repo nixlovemi/pg-body-tracker --draft=false >/dev/null
gh release view "$TAG" --repo nixlovemi/pg-body-tracker --json tagName,isDraft,isPrerelease,assets > "$tmp/published.json"
python3 - "$tmp/release.json" "$tmp/published.json" <<'PY'
import json,sys
a,b=map(lambda p:json.load(open(p)),sys.argv[1:])
a["isDraft"]=False
assert a==b
PY
# Content of the protected ref and tag must not have moved while publishing.
git fetch --no-tags origin "$ref"
[[ "$(git rev-parse FETCH_HEAD)" == "$prev" ]] || fail
[[ "$(bash scripts/verify-tag-ci.sh "$TAG")" == "$SHA" ]] || fail
python3 scripts/sign-deploy-request.py --manifest "$PACKAGE/manifest.json" --key "$tmp/key" \
    --out "$tmp/request" --tag "$TAG" --sha "$SHA" --sequence "$SEQUENCE" --ttl 3600 --approved
# One atomic non-force ref update, with only the two fixed files in the tree.
# No target code or checkout; do not publish the key or private files.
export GIT_INDEX_FILE="$tmp/index"
git read-tree --empty
for name in request.json request.sig; do
    blob=$(git hash-object -w "$tmp/request/$name")
    git update-index --add --cacheinfo "100644,$blob,$name"
done
tree=$(git write-tree)
commit=$(git -c user.name='PG Body Tracker release' -c user.email='pgbt-release@users.noreply.github.com' commit-tree "$tree" -p "$prev" -m "Request release $TAG")
unset GIT_INDEX_FILE
git -c credential.helper= -c 'credential.helper=!gh auth git-credential' push origin "$commit:$ref" >/dev/null
# Request bytes are public, but never log token or raw server response.
python3 scripts/wait-deploy-status.py --request "$tmp/request/request.json" --timeout 2700
