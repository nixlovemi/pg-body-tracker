<?php
declare(strict_types=1);
// Read-only planning helper. Run directly from Bash with PHP CLI, outside web root.
// No proc_open, filesystem mutations, migrations, or authorization to deploy.
if (PHP_SAPI !== 'cli') exit(64);

const MAX_MANIFEST = 24 * 1024 * 1024;
const MAX_FILES = 60000;
const MAX_SCAN = 100000;

function bad(): never { throw new RuntimeException('invalid or unsafe deployment input'); }
function under(string $path, string $prefix): bool {
    return $path === $prefix || str_starts_with($path, $prefix . '/');
}
function safePath(string $p): bool {
    return preg_match('/\A[A-Za-z0-9_.\/+@ -]+\z/D', $p) === 1
        && !str_starts_with($p, '/') && !array_intersect(explode('/', $p), ['', '.', '..']);
}
function protectedPath(string $p, array $policy): bool {
    if (in_array($p, $policy['protected_files'], true)) return true;
    foreach ($policy['protected_prefixes'] as $prefix) if (under($p, $prefix)) return true;
    foreach (explode('/', $p) as $part)
        if (str_starts_with($part, '.env') || in_array($part, ['.git','.htaccess','.htpasswd'], true)) return true;
    return false;
}
function managedPath(string $p, array $policy): bool {
    if (!safePath($p) || protectedPath($p, $policy)) return false;
    if (under($p, 'vendor')) return true;
    if (preg_match('~'.$policy['cron_entrypoint_pattern'].'~D', $p) === 1) return true;
    if (in_array($p, $policy['source_files'], true) ||
        in_array($p, $policy['build_required'], true) ||
        in_array($p, $policy['build_optional'], true)) return true;
    foreach (explode('/', $p) as $part) if (str_starts_with($part, '.')) return false;
    foreach ($policy['source_prefixes'] as $prefix) if (under($p, $prefix)) return true;
    return false;
}
function jsonFile(string $p, ?string $expectedHash = null): array {
    if (!is_file($p) || is_link($p) || filesize($p) > MAX_MANIFEST) bad();
    $raw = file_get_contents($p);
    if ($raw === false || strlen($raw) > MAX_MANIFEST) bad();
    if ($expectedHash !== null && !hash_equals($expectedHash, hash('sha256', $raw))) bad();
    $v = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($v)) bad();
    return $v;
}
function isSha(mixed $s, int $len = 64): bool {
    return is_string($s) && preg_match('/\A[a-f0-9]{'.$len.'}\z/D', $s) === 1;
}
function manifestFiles(array $m, array $policy): array {
    if (($m['schema'] ?? null) !== 1 || !isSha($m['commit'] ?? null, 40)
        || !is_string($m['tag'] ?? null) || !is_array($m['files'] ?? null)
        || !array_is_list($m['files']) || count($m['files']) > MAX_FILES
        || !isSha($m['composer_lock_sha256'] ?? null) || !isSha($m['npm_lock_sha256'] ?? null)) bad();
    $files = []; $size = 0;
    foreach ($m['files'] as $f) {
        if (!is_array($f) || count($f) !== 4 || !is_string($f['path'] ?? null)
            || !managedPath($f['path'], $policy) || isset($files[$f['path']])
            || !is_int($f['size'] ?? null) || $f['size'] < 0 || $f['size'] > 128*1024**2
            || !isSha($f['sha256'] ?? null) || !in_array($f['mode'] ?? null, ['0644','0755'], true)) bad();
        $files[$f['path']] = $f;
        $size += $f['size'];
        if ($size > 1024**3) bad();
    }
    $a = $m['archive'] ?? [];
    if (($a['name'] ?? null) !== 'runtime.tar.gz' || ($a['expanded_size'] ?? null) !== $size
        || !is_int($a['size'] ?? null) || $a['size'] <= 0 || $a['size'] > 256*1024**2
        || !isSha($a['sha256'] ?? null)) bad();
    foreach (array_merge($policy['required_runtime'], $policy['source_files'], $policy['build_required']) as $p)
        if (!isset($files[$p])) bad();
    ksort($files, SORT_STRING);
    return $files;
}
function physicalRoot(string $dir): string {
    $p = realpath($dir);
    if ($p === false || $p === '/' || is_link($dir) || !is_dir($p) || !is_readable($p)) bad();
    return $p;
}
// Inspect only paths already identified by a managed manifest, not unknown uploads.
function inspect(string $root, string $path): array {
    $parts = explode('/', $path); $p = $root;
    foreach ($parts as $i => $part) {
        if (!is_dir($p) || !is_readable($p) || !is_executable($p)) return ['kind'=>'unsafe'];
        $p .= '/' . $part;
        $st = @lstat($p);
        if ($st === false) return ['kind'=>'missing'];
        $kind = $st['mode'] & 0170000;
        if ($i < count($parts)-1) {
            if ($kind !== 0040000) return ['kind'=>'unsafe'];
        } else {
            if ($kind !== 0100000 || $st['nlink'] !== 1 || !is_readable($p)
                || $st['size'] > 128*1024**2) return ['kind'=>'unsafe'];
            $hash = hash_file('sha256', $p);
            if ($hash === false) return ['kind'=>'unsafe'];
            return ['kind'=>'file','size'=>$st['size'],'sha256'=>$hash,'mode'=>sprintf('%04o',$st['mode'] & 07777),'executable'=>($st['mode'] & 0111) !== 0];
        }
    }
    bad();
}
function matches(array $actual, array $expected): bool {
    return $actual['kind'] === 'file' && $actual['size'] === $expected['size']
        && hash_equals($expected['sha256'], $actual['sha256']);
}
// List names only; never follow links or inspect/hash unknown/protected file contents.
function scan(string $root, string $relative, array $policy, array &$names, int &$count, bool $stage): void {
    if (!$stage && $relative !== '' && protectedPath($relative, $policy)) return;
    $p = $root . ($relative === '' ? '' : '/' . $relative);
    $st = @lstat($p);
    if ($st === false) return;
    if (++$count > MAX_SCAN) bad();
    if (($st['mode'] & 0170000) !== 0040000) {
        if ($relative === '' || ($stage && (($st['mode'] & 0170000) !== 0100000 || $st['nlink'] !== 1))) bad();
        $names[$relative] = true;
        return;
    }
    $items = scandir($p);
    if ($items === false) bad();
    foreach ($items as $name) if ($name !== '.' && $name !== '..')
        scan($root, $relative === '' ? $name : $relative.'/'.$name, $policy, $names, $count, $stage);
}

try {
    $opts = getopt('', ['app-root:', 'stage-root:', 'manifest:', 'manifest-sha256:', 'expected-sha:', 'previous-manifest:', 'bootstrap-review:']);
    foreach (['app-root','stage-root','manifest','manifest-sha256','expected-sha'] as $k)
        if (!isset($opts[$k]) || !is_string($opts[$k])) bad();
    if (!isSha($opts['manifest-sha256']) || !isSha($opts['expected-sha'],40)) bad();
    $policy = jsonFile(__DIR__.'/runtime-policy.json');
    $app = physicalRoot($opts['app-root']); $stage = physicalRoot($opts['stage-root']);
    if (under($app,$stage) || under($stage,$app)) bad();
    $m = jsonFile($opts['manifest'],$opts['manifest-sha256']);
    if (!hash_equals($opts['expected-sha'],$m['commit'] ?? '')) bad();
    $new = manifestFiles($m,$policy);
    $previous = isset($opts['previous-manifest']) ? manifestFiles(jsonFile($opts['previous-manifest']),$policy) : [];
    $stageNames=[]; $count=0;
    scan($stage,'',$policy,$stageNames,$count,true);
    if (array_diff_key($new,$stageNames) || array_diff_key($stageNames,$new)) bad();
    $plan = ['schema'=>1,'commit'=>$m['commit'],'first_bootstrap'=>!isset($opts['previous-manifest']),
        'create'=>[], 'replace'=>[], 'unchanged'=>[], 'review_conflicts'=>[],
        'quarantine_candidates'=>[], 'unmanaged_review'=>[], 'unmanaged_root_review'=>[],
        'manifest_sha256'=>$opts['manifest-sha256'], 'preimages'=>[], 'deployment_authorized'=>false];
    foreach ($new as $path=>$entry) {
        if (!matches(inspect($stage,$path),$entry)) bad();
        $actual = inspect($app,$path);
        // Bind the private review to the exact prior state, including intended absences.
        $plan['preimages'][$path] = $actual;
        if ($actual['kind'] === 'unsafe') $plan['review_conflicts'][] = $path;
        elseif ($actual['kind'] === 'missing') $plan['create'][] = $path;
        elseif (matches($actual,$entry) && ($entry['mode'] !== '0755' || $actual['executable']))
            $plan['unchanged'][] = $path;
        elseif (isset($opts['previous-manifest']) && (!isset($previous[$path]) || !matches($actual,$previous[$path])))
            $plan['review_conflicts'][] = $path;
        else $plan['replace'][] = $path;
    }
    foreach (array_diff_key($previous,$new) as $path=>$entry) {
        $actual = inspect($app,$path);
        $plan['preimages'][$path] = $actual;
        if ($actual['kind'] === 'missing') continue;
        if (matches($actual,$entry)) $plan['quarantine_candidates'][] = $path;
        else $plan['review_conflicts'][] = $path;
    }
    // Review unknown files under managed roots; do not even enumerate protected subtrees.
    $names=[]; $count=0;
    foreach (array_merge($policy['source_prefixes'], ['vendor','scripts']) as $prefix)
        scan($app,$prefix,$policy,$names,$count,false);
    $plan['unmanaged_review'] = array_keys(array_diff_key($names,$new,$previous));
    // The root may contain local entrypoints, logs or backups outside managed trees.
    // Report names only, without recursively traversing unrelated root directories.
    $knownRoots = [];
    foreach (array_merge($policy['source_prefixes'], $policy['source_files'], ['vendor','scripts']) as $p)
        $knownRoots[explode('/', $p)[0]] = true;
    $rootItems = scandir($app);
    if ($rootItems === false) bad();
    foreach ($rootItems as $name)
        if ($name !== '.' && $name !== '..' && !isset($knownRoots[$name]) && !protectedPath($name,$policy))
            $plan['unmanaged_root_review'][] = $name;
    // database outside migrations and any siblings of managed nested prefixes.
    $db = $app.'/database';
    if (is_dir($db) && !is_link($db)) {
        $items = scandir($db);
        if ($items === false) bad();
        foreach ($items as $name)
            if (!in_array($name,['.','..','migrations'],true) && !protectedPath('database/'.$name,$policy))
                $plan['unmanaged_root_review'][] = 'database/'.$name;
    }
    ksort($plan['preimages'], SORT_STRING);
    foreach (['create','replace','unchanged','review_conflicts','quarantine_candidates','unmanaged_review','unmanaged_root_review'] as $k)
        sort($plan[$k], SORT_STRING);
    $plan['review_sha256'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    if (isset($opts['bootstrap-review'])) {
        if (!$plan['first_bootstrap'] || $plan['review_conflicts']) bad();
        $review = jsonFile($opts['bootstrap-review']);
        if (($review['schema'] ?? null) !== 1
            || ($review['review_sha256'] ?? null) !== $plan['review_sha256']
            || !isSha($review['backup_sha256'] ?? null)
            || !is_array($review['decisions'] ?? null) || !array_is_list($review['decisions'])) bad();
        $unknown = array_fill_keys(array_merge($plan['unmanaged_review'],$plan['unmanaged_root_review']),true);
        $seen = []; $quarantine = [];
        foreach ($review['decisions'] as $decision) {
            $path = $decision['path'] ?? null;
            if (!is_string($path) || !isset($unknown[$path]) || isset($seen[$path])) bad();
            $seen[$path] = true;
            $action = $decision['action'] ?? null;
            if ($action === 'preserve') {
                // Vendor must match the package; legacy dependency extras cannot remain silently.
                if (under($path,'vendor') || count($decision) !== 2) bad();
            } elseif ($action === 'quarantine') {
                if (count($decision) !== 3 || !managedPath($path,$policy)
                    || !isSha($decision['sha256'] ?? null)) bad();
                $actual = inspect($app,$path);
                if ($actual['kind'] !== 'file' || !hash_equals($decision['sha256'],$actual['sha256'])) bad();
                $quarantine[$path] = $actual;
            } else bad();
        }
        if (array_diff_key($unknown,$seen)) bad();
        ksort($quarantine,SORT_STRING);
        $plan['bootstrap_review_verified'] = true;
        $plan['bootstrap_backup_sha256'] = $review['backup_sha256'];
        $plan['bootstrap_review_sha256'] = hash_file('sha256',$opts['bootstrap-review']);
        $plan['bootstrap_quarantine_preimages'] = $quarantine;
        // Digest binds operator's review, not proof of backup restoration or authority to deploy.
    }
    // Private stdout: never post this result or local names to GitHub.
    echo json_encode($plan, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Overlay plan rejected.\n");
    exit(1);
}
