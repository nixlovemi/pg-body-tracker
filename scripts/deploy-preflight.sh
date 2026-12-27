#!/usr/bin/env bash
# Read-only hosting capability check. Never boots Laravel or writes files.
set -uo pipefail
set +x
umask 077

usage() {
    cat <<'USAGE'
Usage: bash deploy-preflight.sh --app-root DIR --document-root DIR --private-root DIR --php BIN [--min-free-kib N] [--max-private-kib N]
Use the actual DirectAdmin document root and the PHP binary used by cron.
Exit: 0 = capability checks passed; 1 = blockers; 64 = invalid arguments.
The report is private; no files, database, cron or application state are changed.
USAGE
}
app='' doc='' private='' php='' minimum=1048576 maximum=4194304
while (( $# )); do
    case "$1" in
        --help) usage; exit 0 ;;
        --app-root|--document-root|--private-root|--php|--min-free-kib|--max-private-kib)
            (( $# >= 2 )) && [[ -n "$2" && "$2" != --* ]] || { usage >&2; exit 64; }
            case "$1" in
                --app-root) app="$2" ;;
                --document-root) doc="$2" ;;
                --private-root) private="$2" ;;
                --php) php="$2" ;;
                --min-free-kib) minimum="$2" ;;
                --max-private-kib) maximum="$2" ;;
            esac
            shift 2 ;;
        *) usage >&2; exit 64 ;;
    esac
done
[[ "$app" == /* && "$doc" == /* && "$private" == /* && -n "$php" &&
   "$minimum" =~ ^[1-9][0-9]{0,9}$ && "$maximum" =~ ^[1-9][0-9]{0,9}$ ]] || { usage >&2; exit 64; }

failures=0
ok() { printf 'OK %s\n' "$*"; }
warn() { printf 'WARN %s\n' "$*"; }
fail() { printf 'FAIL %s\n' "$*"; failures=$((failures + 1)); }
inside() { [[ "$1" == "$2" || "$2" == / || "$1" == "$2/"* ]]; }
resolve() { (cd -P -- "$1" 2>/dev/null && pwd -P); }

printf 'PGBT-009 read-only preflight v2\n'
ok "Bash ${BASH_VERSION}"
for tool in curl flock df du stat awk tar gzip base64 sha256sum openssl; do
    if command -v "$tool" >/dev/null 2>&1; then ok "command: $tool"; else fail "command missing: $tool"; fi
done
if command -v git >/dev/null 2>&1; then ok 'command: git'; else warn 'Git unavailable (optional for package deployment)'; fi

if command -v "$php" >/dev/null 2>&1; then
    # Production lock constraints currently imply PHP 8.1 through 8.4.
    # This is a screening check, not a substitute for Composer platform checks.
    if "$php" -r '
        echo "PHP ", PHP_VERSION, " (", PHP_SAPI, ")\n";
        $extensions = get_loaded_extensions();
        sort($extensions, SORT_STRING);
        echo "Extensions: ", implode(", ", $extensions), "\n";
        $missing = [];
        foreach (["ctype","curl","dom","exif","fileinfo","gd","iconv","json","libxml","mbstring","openssl","pcre","PDO","pdo_mysql","tokenizer","xml","zlib"] as $ext) {
            if (!extension_loaded($ext)) $missing[] = $ext;
        }
        // Deployment launches processes in Bash, never in PHP (as in OCITARE UAT).
        // This does not certify application features that might need subprocesses.
        if (!function_exists("proc_open")) echo "WARN proc_open unavailable; Bash deploy runner required; validate application subprocess-dependent features separately\n";
        else echo "OK proc_open available (not required by Bash deploy runner)\n";
        if (!function_exists("flock")) $missing[] = "flock (PHP)";
        if ($missing) echo "Missing runtime capabilities: ", implode(", ", $missing), "\n";
        echo "PCNTL watchdog: ", function_exists("pcntl_alarm") && function_exists("pcntl_async_signals") && function_exists("pcntl_signal") ? "available" : "unavailable", "\n";
        exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80100 && PHP_VERSION_ID < 80500 && !$missing ? 0 : 1);
    ' 2>/dev/null; then ok 'PHP runtime screening'; else fail 'PHP CLI version/extensions/functions incompatible or unreadable'; fi
else
    fail 'Selected PHP executable unavailable'
fi
if command -v timeout >/dev/null 2>&1; then
    ok 'command: timeout (email watchdog alternative)'
elif command -v "$php" >/dev/null 2>&1 && "$php" -r 'exit(function_exists("pcntl_alarm") && function_exists("pcntl_async_signals") && function_exists("pcntl_signal") ? 0 : 1);' >/dev/null 2>&1; then
    ok 'PCNTL watchdog available without timeout'
else
    fail 'Neither timeout nor PCNTL watchdog is available'
fi

app_real=$(resolve "$app") || app_real=''
doc_real=$(resolve "$doc") || doc_real=''
private_real=$(resolve "$private") || private_real=''
if [[ -z "$app_real" ]]; then
    fail 'Application root missing or inaccessible'
else
    ok 'Application root exists (physical directory)'
    if [[ -w "$app_real" && -x "$app_real" ]]; then ok 'application root writable'; else warn 'application root not writable; existing installation can only be inspected'; fi
    for file in artisan bootstrap/app.php composer.lock public/index.php vendor/autoload.php .env; do
        if [[ -f "$app_real/$file" && -r "$app_real/$file" ]]; then ok "application file: $file"; else fail "application file missing/unreadable: $file"; fi
    done
    for dir in storage storage/app storage/framework storage/logs bootstrap/cache; do
        if [[ -d "$app_real/$dir" && -r "$app_real/$dir" && -w "$app_real/$dir" && -x "$app_real/$dir" ]]; then ok "runtime directory accessible: $dir"; else fail "runtime directory missing/not writable: $dir"; fi
    done
    if [[ -f "$app_real/resources/views/layout/partials/google-analytics.blade.php" && -r "$app_real/resources/views/layout/partials/google-analytics.blade.php" ]]; then
        ok 'preserve: production layout Analytics partial'
    else
        fail 'Production layout Analytics partial missing/unreadable; reconcile include before bootstrap'
    fi
    for file in .htaccess public/.htaccess public/sitemap.xml; do
        if [[ -f "$app_real/$file" && -r "$app_real/$file" ]]; then ok "preserve/inventory: $file"; else warn "preserve/inventory missing or unreadable: $file"; fi
    done
    if [[ -e "$app_real/.git" || -L "$app_real/.git" ]]; then
        warn 'Git metadata exists at application root; do not modify it'
    elif command -v git >/dev/null 2>&1; then
        if git -C "$app_real" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
            warn 'Application is inside a Git checkout; inspect privately before bootstrap'
        else
            ok 'No Git checkout detected at application root'
        fi
    else
        warn 'No local .git entry; ancestor checkout status unknown'
    fi
fi
if [[ -z "$doc_real" ]]; then
    fail 'Operator-supplied document root missing or inaccessible'
elif [[ -n "$app_real" && "$doc_real" == "$app_real" ]]; then
    fail 'Document root equals application root; isolate Laravel private files before activation'
elif [[ -n "$app_real" ]] && inside "$app_real" "$doc_real"; then
    fail 'Application root is exposed beneath document root'
elif [[ -n "$app_real" && "$doc_real" == "$(resolve "$app_real/public")" ]]; then
    ok 'Operator-supplied document root matches Laravel public directory'
else
    warn 'Separate document root; verify front controller/alias mapping manually'
fi

if [[ -z "$private_real" ]]; then
    fail 'Private deployment root missing; create it only during approved bootstrap'
elif [[ -L "${private%/}" || -z "$app_real" || -z "$doc_real" ]] || inside "$private_real" "$app_real" || inside "$private_real" "$doc_real" || inside "$app_real" "$private_real" || inside "$doc_real" "$private_real"; then
    fail 'Private deployment root is a symlink, overlaps roots, or roots are unknown'
else
    for sub in '' control staging releases backups state logs; do
        dir="$private_real${sub:+/$sub}"
        label="${sub:-root}"
        if [[ -d "$dir" && ! -L "$dir" && -O "$dir" && -r "$dir" && -w "$dir" && -x "$dir" &&
              "$(stat -c '%a' -- "$dir" 2>/dev/null)" == 700 ]]; then
            ok "private directory: $label (owner, 700, accessible)"
        else
            fail "private directory: $label must exist, be owned by cron user, non-symlink, accessible, mode 700"
        fi
    done
    # Screen the entire private deployment tree, not only known release folders.
    # No following symlinks, no deletion, no assumed quota. The executor must
    # reserve space for the incoming archive, expansion, backups and safety margin.
    used=$(du -sk -- "$private_real" 2>/dev/null | awk 'NR == 1 { print $1 }') || used=''
    if [[ "$used" =~ ^[0-9]{1,15}$ ]] && (( 10#$used < 10#$maximum )); then
        ok "private deployment storage: $used KiB used (screening cap $maximum)"
    else
        fail "private deployment storage: cap reached/exceeded or usage unknown (cap $maximum KiB)"
    fi
    # Lock an existing directory descriptor read-only; never create a lock file.
    if ( exec 9< "$private_real" && flock -n 9 ) 2>/dev/null; then ok 'flock read-only descriptor'; else fail 'flock operation failed'; fi
fi

for label in application private; do
    case "$label" in application) dir="$app_real" ;; private) dir="$private_real" ;; esac
    [[ -n "$dir" ]] || continue
    free=$(df -Pk -- "$dir" 2>/dev/null | awk 'NR > 1 {print $4}') || free=''
    if [[ "$free" =~ ^[0-9]{1,15}$ ]] && (( 10#$free >= 10#$minimum )); then
        ok "$label filesystem: $free KiB available (screening minimum $minimum)"
    else
        fail "$label filesystem: insufficient or unknown available space"
    fi
done
warn 'Disk quota, prospective staging/backup size, retention and actual write operations require separate verification'

# A fixed synthetic USTAR/gzip fixture with a path >100 bytes.
# Stream one entry to stdout (no extraction into filesystem).
fixture='H4sIAAAAAAACA+3OQQqDQAyF4Vn3FL2ANmoo9DgzYEVcKGMGPH6n3Qjd1g4I/7d54S2SLHEOfW2buf+R7K76yew7RRrd53ffaautu4orIK3mYz5/9N7nuFmK/c0X8MObyxCsEnlU83RxAAAAAAAAAAAAAAAAAIDTeAGiJCuRACgAAA=='
printf -v member 'fixture/%0100d/probe.txt' 0
member=${member//0/a}
if extracted=$(printf '%s' "$fixture" | base64 -d | tar -xzOf - "$member" 2>/dev/null) && [[ "$extracted" == 'pgbt-009-ok' ]]; then
    ok 'gzip/USTAR long-path extraction to stdout'
else
    fail 'gzip/USTAR extraction unavailable or incorrect'
fi

for endpoint in https://github.com/ https://api.github.com/repos/nixlovemi/pg-body-tracker; do
    # -q disables user curl config; no credentials, no response body or headers logged.
    if curl -q --fail --silent --head --location --max-redirs 3 --connect-timeout 10 --max-time 20 --proto '=https' --proto-redir '=https' --output /dev/null "$endpoint" 2>/dev/null; then
        ok "HTTPS reachability: $endpoint"
    else
        fail "HTTPS reachability: $endpoint"
    fi
done
warn 'Actual release asset redirects, web PHP/SAPI, HTTP access controls, quotas and Composer platform requirements are not certified by this check'
printf 'Result: %d blocker(s)\n' "$failures"
(( failures == 0 ))
