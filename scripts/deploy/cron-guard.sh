#!/usr/bin/env bash
# Install privately once, outside app root. Stable protocol v1, no deployment effects.
# The caller must schedule *every* application cron through this guard.
set -euo pipefail
set +x
umask 077
reject() { printf '%s\n' 'PG cron guard: invalid configuration or unavailable lock.' >&2; exit 1; }
skip() { printf '%s\n' 'PG cron guard: paused for deployment.'; exit 0; }
[[ $# -ge 3 ]] || reject
app=$1 php=$2 entry=$3
shift 3
# Legacy flat entries and the dedicated directory for future jobs. No arbitrary shell commands.
[[ "$entry" =~ ^scripts/(cron/)?[a-z][a-z0-9-]*[.]php$ ]] || reject
[[ "$app" == /* && "$php" == /* && -x "$php" && -f "$php" ]] || reject
base=$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P) || reject
app=$(cd -P -- "$app" && pwd -P) || reject
[[ "$base" != / && "$app" != / && "$base" != "$app" && "$base" != "$app/"* && "$app" != "$base/"* ]] || reject
state="$base/state"
lock="$state/application.lock"
pause="$state/application.pause"
# Never create/recreate the lock or accept symlinked state.
for dir in "$base" "$state" "$base/control"; do
    [[ -d "$dir" && ! -L "$dir" && -O "$dir" && "$(stat -c '%a' -- "$dir")" == 700 ]] || reject
done
[[ -f "$lock" && ! -L "$lock" && -O "$lock" && "$(stat -c '%a:%h' -- "$lock")" == 600:1 ]] || reject
paused() { [[ -e "$pause" || -L "$pause" ]]; }
if paused; then skip; fi
# Descriptor remains open across exec, so the lock spans PHP bootstrap and work.
exec 9< "$lock" || reject
# Verify the opened inode is the same permanent lock (Linux host).
[[ "$(stat -Lc '%d:%i' -- /proc/self/fd/9)" == "$(stat -c '%d:%i' -- "$lock")" ]] || reject
if flock -s -n -E 75 9; then :; else
    rc=$?
    [[ "$rc" == 75 ]] && skip
    reject
fi
if paused; then skip; fi
# Resolve only after admission; no direct PHP invocation of symlinked code.
[[ -d "$app/scripts" && ! -L "$app/scripts" ]] || reject
if [[ "$entry" == scripts/cron/* ]]; then
    [[ -d "$app/scripts/cron" && ! -L "$app/scripts/cron" ]] || reject
fi
[[ -f "$app/$entry" && ! -L "$app/$entry" && "$(stat -c '%h' -- "$app/$entry")" == 1 ]] || reject
cd -- "$app" || reject
exec "$php" "$app/$entry" "$@"
