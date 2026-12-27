<?php
declare(strict_types=1);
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
        clearstatcache(true,$p);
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
    clearstatcache(true,$p);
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

function buildOverlayPlan(string $app,string $stage,string $manifestPath,string $manifestSha,string $expectedSha,array $policy,?string $previousPath=null,?string $reviewPath=null): array {
    $app = physicalRoot($app); $stage = physicalRoot($stage);
    if (under($app,$stage) || under($stage,$app)) bad();
    $m = jsonFile($manifestPath,$manifestSha);
    if (!hash_equals($expectedSha,$m['commit'] ?? '')) bad();
    $new = manifestFiles($m,$policy);
    $previous = $previousPath !== null ? manifestFiles(jsonFile($previousPath),$policy) : [];
    $stageNames=[]; $count=0;
    scan($stage,'',$policy,$stageNames,$count,true);
    if (array_diff_key($new,$stageNames) || array_diff_key($stageNames,$new)) bad();
    $plan = ['schema'=>1,'commit'=>$m['commit'],'first_bootstrap'=>$previousPath === null,
        'create'=>[], 'replace'=>[], 'unchanged'=>[], 'review_conflicts'=>[],
        'quarantine_candidates'=>[], 'unmanaged_review'=>[], 'unmanaged_root_review'=>[],
        'manifest_sha256'=>$manifestSha, 'preimages'=>[], 'deployment_authorized'=>false];
    foreach ($new as $path=>$entry) {
        if (!matches(inspect($stage,$path),$entry)) bad();
        $actual = inspect($app,$path);
        // Bind the private review to the exact prior state, including intended absences.
        $plan['preimages'][$path] = $actual;
        if ($actual['kind'] === 'unsafe') $plan['review_conflicts'][] = $path;
        elseif ($actual['kind'] === 'missing') $plan['create'][] = $path;
        elseif (matches($actual,$entry) && $actual['mode'] === $entry['mode'])
            $plan['unchanged'][] = $path;
        elseif ($previousPath !== null && (!isset($previous[$path]) || !matches($actual,$previous[$path])))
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
    if ($reviewPath !== null) {
        if (!$plan['first_bootstrap'] || $plan['review_conflicts']) bad();
        $review = jsonFile($reviewPath);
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
        $plan['bootstrap_review_sha256'] = hash_file('sha256',$reviewPath);
        $plan['bootstrap_quarantine_preimages'] = $quarantine;
        // Digest binds operator's review, not proof of backup restoration or authority to deploy.
    }
    return $plan;
}
