#!/usr/bin/env bash
# One-time, disarmed bootstrap. Run as the DirectAdmin cron user.
# Does not touch the live app, DB, crontab, maintenance flags or GitHub.
set -euo pipefail
set +x
umask 077
reject() { printf 'FAIL bootstrap: %s\n' "$1" >&2; exit 1; }
ok() { printf 'OK %s\n' "$1"; }
[[ $# == 6 ]] || reject 'usage: {init|verify} APP DOCUMENT_ROOT PRIVATE PHP CONTROL_SHA256'
action=$1 app=$2 doc=$3 private=$4 php=$5 digest=$6
[[ "$action" =~ ^(init|verify)$ && "$digest" =~ ^[a-f0-9]{64}$ ]] || reject 'arguments'
for p in "$app" "$doc" "$private"; do
    [[ "$p" == /* && "$p" != / && -d "$p" && ! -L "$p" && "$p" == "$(cd -P -- "$p" && pwd -P)" ]] || reject 'physical roots'
done
[[ "$doc" == "$app" && "$private" != "$app" && "$private" != "$app/"* && "$app" != "$private/"* ]] || reject 'fixed Apache root or private separation'
[[ "$php" == /* && -f "$php" && -x "$php" ]] || reject 'PHP binary'
control=$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
[[ "$control" == "$private/control" ]] || reject 'control location'
dir() { [[ -d "$1" && ! -L "$1" && -O "$1" && "$(stat -c '%a' -- "$1")" == 700 ]]; }
file() { [[ -f "$1" && ! -L "$1" && -O "$1" && "$(stat -c '%a:%h' -- "$1")" == 600:1 ]]; }
absent() { [[ ! -e "$1" && ! -L "$1" ]]; }
empty() { [[ -z "$(find "$1" -mindepth 1 -maxdepth 1 -printf x -quit)" ]]; }
dir "$private" && dir "$control" || reject 'private modes'
[[ -O "$app" && -w "$app" && "$(stat -c '%d' -- "$app")" == "$(stat -c '%d' -- "$private")" ]] || reject 'app ownership/writeability or filesystem'
# Explicit independent digest from the reviewed bundle; never trust an uploaded manifest alone.
manifest="$control/control.sha256"
file "$manifest" && [[ "$(sha256sum -- "$manifest" | cut -d' ' -f1)" == "$digest" ]] || reject 'control manifest digest'
files=(bootstrap-host.sh cron-guard.sh execute-release.sh fetch-release.php laravel-lifecycle.php
 legacy-public.htaccess legacy-root.htaccess lifecycle.php migration-gate.php migration-schema-audit.sql
 overlay-planning.php overlay-transaction.php plan-ftp-overlay.php polling.php prepare-approvals.php
 prepare-release.php private-release-state.php request-validation.php retention-history.php retention.php
 runtime-policy.json runtime-validation.php server-adapter.php server-probe.php server-release-step.php
 stage-archive.php verified-overlay.php)
expected=$(printf '%s\n' "${files[@]}" | LC_ALL=C sort)
actual=$(LC_ALL=C sed -nE 's/^[a-f0-9]{64}  ([a-z0-9.-]+)$/\1/p' "$manifest" | LC_ALL=C sort)
[[ "$actual" == "$expected" && "$(wc -l < "$manifest")" == "${#files[@]}" ]] || reject 'control inventory'
for name in "${files[@]}"; do file "$control/$name" || reject 'control file mode'; done
[[ "$(find "$control" -mindepth 1 -maxdepth 1 -printf '%f\n' | LC_ALL=C sort)" == "$(printf '%s\n' "${files[@]}" control.sha256 | LC_ALL=C sort)" ]] || reject 'unexpected control file'
(cd "$control" && sha256sum --strict --check --status control.sha256) || reject 'control bytes'
# Never arm, create approval files, or reset an existing ledger.
for name in poll.enabled execute.enabled retention.enabled execution-approval.json migration-approval.json overlay-approval.json bootstrap-review.json previous-manifest.json; do
    absent "$control/$name" || reject 'control already armed or reviewed'
done
absent "$app/.pgbt-maintenance" || reject 'live maintenance marker'
# Rules already installed by the operator; merely compare, never rewrite them.
for path in .htaccess public/.htaccess; do
    [[ -f "$app/$path" && ! -L "$app/$path" && "$(stat -c '%h' -- "$app/$path")" == 1 ]] || reject 'Apache rule file'
done
[[ -d "$app/public" && ! -L "$app/public" ]] || reject 'public directory'
cmp -s "$app/.htaccess" "$control/legacy-root.htaccess" && cmp -s "$app/public/.htaccess" "$control/legacy-public.htaccess" || reject 'Apache rule drift'
"$php" -r 'exit(PHP_SAPI==="cli" && PHP_VERSION_ID>=80300 && PHP_VERSION_ID<80400 && function_exists("posix_geteuid") && function_exists("flock") && function_exists("curl_init") && function_exists("openssl_verify") && function_exists("random_bytes") && extension_loaded("pdo_mysql") ? 0 : 1);' >/dev/null 2>&1 || reject 'PHP 8.3 capabilities'
for name in "${files[@]}"; do
    if [[ "$name" == *.php ]]; then "$php" -l "$control/$name" >/dev/null 2>&1 || reject 'PHP syntax'; fi
done
ok 'reviewed private control, fixed web rules and PHP'
dirs=(state staging releases backups logs)
children=(state/history state/restore-attestations state/seen-requests)
# Only init an entirely pristine state. Partial/previous installations require review,
# never delete locks, ledger, incoming, history, backups or markers to try again.
if [[ "$action" == init ]]; then
    for name in "${dirs[@]}"; do
        p="$private/$name"
        if ! absent "$p"; then dir "$p" && empty "$p" || reject 'nonempty or unsafe deployment directory'; fi
    done
    for name in "${dirs[@]}" "${children[@]}"; do
        p="$private/$name"
        if absent "$p"; then mkdir -m 700 -- "$p" || reject 'private directory creation'; fi
        dir "$p" || reject 'private directory'
    done
    # noclobber with 077; exclusive creation prevents overwriting original state.
    (set -C; : > "$private/state/deploy.lock" && : > "$private/state/application.lock" &&
     printf '%s\n' '{"schema":1,"highest_sequence":0,"request_id":null,"status":"idle","manifest_sha256":null,"commit":null}' > "$private/state/request-ledger.json") || reject 'initial state creation'
fi
for name in "${dirs[@]}" "${children[@]}"; do
    dir "$private/$name" || reject 'private directory'
    [[ "$(stat -c '%d' -- "$private/$name")" == "$(stat -c '%d' -- "$app")" ]] || reject 'private filesystem'
done
for name in deploy.lock application.lock request-ledger.json; do file "$private/state/$name" || reject 'state file'; done
for name in "${children[@]}" staging releases backups; do empty "$private/$name" || reject 'existing deployment evidence'; done
# No unexpected state is allowed, including a polling cursor, approval or incident.
[[ "$(find "$private/state" -mindepth 1 -maxdepth 1 -printf '%f\n' | LC_ALL=C sort)" == "$(printf '%s\n' application.lock deploy.lock history request-ledger.json restore-attestations seen-requests | LC_ALL=C sort)" ]] || reject 'unexpected state'
for name in deploy.lock application.lock; do
    (
        exec 8< "$private/state/$name"
        [[ "$(stat -Lc '%d:%i' /proc/self/fd/8)" == "$(stat -c '%d:%i' "$private/state/$name")" ]] &&
        flock -x -n 8 &&
        # A new open description must contend, while PHP inherits the original.
        ! flock -x -n "$private/state/$name" true &&
        "$php" -r '$h=fopen("php://fd/8","rb"); exit($h && flock($h,LOCK_EX|LOCK_NB)?0:1);'
    ) >/dev/null 2>&1 || reject 'permanent lock contention or inheritance'
done
# Exercise the actual control status parser; no Laravel bootstrap and no writes.
result=$(bash "$control/execute-release.sh" status "$app" "$private" "$php") || reject 'idle status'
[[ "$result" == '{"schema":1,"ready":false,"phase":"idle","request_id":null,"tag":null,"commit":null}' ]] || reject 'not idle'
# Disposable same-filesystem rename rehearsal exclusively in private space.
scratch=$(mktemp -d "$private/logs/.bootstrap-XXXXXX") || reject 'scratch'
trap 'rm -f -- "$scratch/from" "$scratch/to"; rmdir -- "$scratch" || true' EXIT
printf '%s\n' pgbt-bootstrap-v1 > "$scratch/from"
mv -- "$scratch/from" "$scratch/to"
[[ "$(cat "$scratch/to")" == pgbt-bootstrap-v1 ]] || reject 'scratch rename'
ok 'idle ledger, permanent locks and private rename'
printf '%s\n' 'BOOTSTRAP LOCAL CHECK PASSED (disarmed; host acceptance still pending)'
