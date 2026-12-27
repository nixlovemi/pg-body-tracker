#!/usr/bin/env bash
# Candidate private production launcher. Disabled unless local explicit approval.
# Never schedule before the host acceptance window.
set -euo pipefail
set +x
umask 077
reject() { printf '%s\n' 'Deployment launcher rejected; inspect private state.' >&2; exit 1; }
[[ $# == 4 ]] || reject
action=$1 app=$2 private=$3 php=$4
[[ "$action" =~ ^(apply|watchdog|status|retention)$ && "$app" == /* && "$private" == /* && "$php" == /* && -x "$php" ]] || reject
[[ "$app" == "$(cd -P -- "$app" && pwd -P)" && "$private" == "$(cd -P -- "$private" && pwd -P)" ]] || reject
[[ "$app" != / && "$private" != / && "$app" != "$private" && "$app" != "$private/"* && "$private" != "$app/"* ]] || reject
control=$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P) || reject
[[ "$control" == "$private/control" ]] || reject
for d in "$private" "$control" "$private/state"; do
    [[ -d "$d" && ! -L "$d" && -O "$d" && "$(stat -c '%a' -- "$d")" == 700 ]] || reject
done
for f in "$private/state/deploy.lock" "$private/state/application.lock"; do
    [[ -f "$f" && ! -L "$f" && -O "$f" && "$(stat -c '%a:%h' -- "$f")" == 600:1 ]] || reject
done
exec 8< "$private/state/deploy.lock"
[[ "$(stat -Lc '%d:%i' -- /proc/self/fd/8)" == "$(stat -c '%d:%i' -- "$private/state/deploy.lock")" ]] || reject
if ! flock -x -n 8; then reject; fi
# Status only uses deployment lock; no application mutation.
if [[ "$action" != status && "$action" != retention ]]; then
    exec 9< "$private/state/application.lock"
    [[ "$(stat -Lc '%d:%i' -- /proc/self/fd/9)" == "$(stat -c '%d:%i' -- "$private/state/application.lock")" ]] || reject
    if ! flock -x -n 9; then reject; fi
fi
# Each PHP process inherits the same open file descriptions. No PHP subprocess.
step() { "$php" "$control/server-release-step.php" "$1" "$app" "$private"; }
if [[ "$action" != apply ]]; then step "$action"; exit; fi
# Begin must validate the arm marker/request/approval before any side effect.
step begin >/dev/null 2>&1 || reject
# If a later step fails, try to close admission; an abrupt kill needs watchdog.
for phase in close precheck overlay migrate config-clear route-clear view-clear internal open external finish; do
    if ! step "$phase" >/dev/null 2>&1; then step fail >/dev/null 2>&1 || true; reject; fi
done
printf '%s\n' 'Deployment candidate completed.'
