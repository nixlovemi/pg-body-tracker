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
PARTIAL=${PGBT_RECOVER_PARTIAL_RELEASE:-false}
EXPIRED=${PGBT_RECOVER_EXPIRED_FIRST_REQUEST:-false}
[[ "$PARTIAL" == true || "$PARTIAL" == false ]] || fail
[[ "$EXPIRED" == true || "$EXPIRED" == false ]] || fail
if [[ "$EXPIRED" == true ]]; then
    [[ "$PARTIAL" == false && "$SEQUENCE" == 1 && "$TAG" == beta.4.2.0 &&
       "$SHA" == e66091b41ffb7858dd09e6280e86731f98081977 ]] || fail
fi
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
verify_expired_recovery() {
    gh api repos/nixlovemi/pg-body-tracker/actions/artifacts/17947768338 > "$tmp/original-artifact.json"
    python3 scripts/recover-first-deploy-request.py prepublish --ref "$prev" --public-key "$tmp/public.pem" \
        --artifact "$tmp/original-artifact.json" "$@"
}
if [[ "$EXPIRED" == true ]]; then
    verify_expired_recovery
elif [[ "$SEQUENCE" == 1 ]]; then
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
# Only the explicit recovery modes may reuse the existing release.
snapshot() {
    gh release view "$TAG" --repo nixlovemi/pg-body-tracker --json databaseId,tagName,isDraft,isPrerelease,assets > "$tmp/$1.json"
    python3 scripts/verify-release-publication.py snapshot --release "$tmp/$1.json" --tag "$TAG" \
        --package "$PACKAGE" --phase "$2" > "$tmp/$1.identity"
}
compare_bytes() {
    mkdir "$tmp/$1"
    gh release download "$TAG" --repo nixlovemi/pg-body-tracker --dir "$tmp/$1" --pattern manifest.json --pattern runtime.tar.gz
    cmp -s "$PACKAGE/manifest.json" "$tmp/$1/manifest.json" || fail
    cmp -s "$PACKAGE/runtime.tar.gz" "$tmp/$1/runtime.tar.gz" || fail
}
verify_recovery_release() {
    gh api "repos/nixlovemi/pg-body-tracker/releases/tags/$TAG" > "$tmp/recovery.json"
    python3 scripts/verify-release-publication.py recovery-release --release "$tmp/recovery.json"
}
if [[ "$PARTIAL" == true ]]; then
    [[ "$SEQUENCE" == 1 && "$prev" == 24b533650a8336e29a88f6fd077b0662d9190ac5 ]] || fail
fi
if [[ "$PARTIAL" == true || "$EXPIRED" == true ]]; then
    python3 scripts/verify-release-publication.py recovery-package --package "$PACKAGE" --tag "$TAG" --sha "$SHA"
    verify_recovery_release
    snapshot before published
else
    gh release create "$TAG" "$PACKAGE/manifest.json" "$PACKAGE/runtime.tar.gz" --repo nixlovemi/pg-body-tracker \
        --verify-tag --draft --title "$TAG" --notes "Verified runtime for $SHA" >/dev/null
    snapshot before draft
    compare_bytes draft-download
    [[ "$(bash scripts/verify-tag-ci.sh "$TAG")" == "$SHA" ]] || fail
    gh release edit "$TAG" --repo nixlovemi/pg-body-tracker --draft=false >/dev/null
fi
# Check the stable identities and the actual published bytes (not volatile
# metadata such as URLs or counters). Recovery never creates/edits a release.
snapshot published published
cmp -s "$tmp/before.identity" "$tmp/published.identity" || fail
compare_bytes published-download
snapshot final published
cmp -s "$tmp/published.identity" "$tmp/final.identity" || fail
if [[ "$PARTIAL" == true || "$EXPIRED" == true ]]; then
    verify_recovery_release
fi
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
if [[ "$EXPIRED" == true ]]; then
    verify_expired_recovery --replacement "$tmp/request"
    git fetch --no-tags origin "$ref"
    [[ "$(git rev-parse FETCH_HEAD)" == "$prev" ]] || fail
fi
git -c credential.helper= -c 'credential.helper=!gh auth git-credential' push origin "$commit:$ref" >/dev/null
if [[ "$EXPIRED" == true ]]; then
    request_id=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["request_id"])' "$tmp/request/request.json")
    printf 'Replacement published. Ref commit: %s. Request UUID: %s. Awaiting supervised apply and independent confirmation.\n' \
        "$commit" "$request_id"
    exit 0
fi
# Request bytes are public, but never log token or raw server response.
python3 scripts/wait-deploy-status.py --request "$tmp/request/request.json" --timeout 2700
