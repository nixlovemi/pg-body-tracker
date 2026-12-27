<?php
declare(strict_types=1);
// File-only transaction primitives. Callers must hold deployment/admission locks
// and ensure exclusive web/FTP maintenance. No application code or database access.

const MAX_JOURNAL = 48 * 1024 * 1024;

function txSame(array $a,array $b): bool {
    if (($a['kind']??null) !== ($b['kind']??null)) return false;
    if ($a['kind']==='missing') return true;
    return $a['kind']==='file' && $a['size']===$b['size'] && $a['mode']===$b['mode']
        && hash_equals($a['sha256'],$b['sha256']);
}
function txState(array $s): array {
    if (($s['kind']??null)==='missing') return ['kind'=>'missing'];
    if (($s['kind']??null)!=='file' || !is_int($s['size']??null) || $s['size']<0 || $s['size']>128*1024**2
        || !isSha($s['sha256']??null) || !is_string($s['mode']??null)
        || !preg_match('/\A0[0-7]{3}\z/D',$s['mode'])) bad();
    return ['kind'=>'file','size'=>$s['size'],'sha256'=>$s['sha256'],'mode'=>$s['mode']];
}
function txAfter(array $f): array {
    return txState(['kind'=>'file','size'=>$f['size'],'sha256'=>$f['sha256'],'mode'=>$f['mode']]);
}
function txStat(string $p): array|false {
    clearstatcache(true,$p);
    return @lstat($p);
}
function txAssertOwnedFile(string $p): void {
    $s=txStat($p);
    if ($s===false || ($s['mode']&0170000)!==0100000 || $s['nlink']!==1
        || $s['uid']!==posix_geteuid() || $s['gid']!==posix_getegid()) bad();
}
function txDir(string $p,int $device): void {
    $s=txStat($p);
    if ($s===false || ($s['mode']&0170000)!==0040000 || $s['dev']!==$device
        || $s['uid']!==posix_geteuid() || !is_writable($p) || !is_executable($p)) bad();
}
function txRootId(string $app): array {
    $s=txStat($app);
    if ($s===false || ($s['mode']&0170000)!==0040000) bad();
    return ['dev'=>$s['dev'],'ino'=>$s['ino']];
}
function txSync($handle): void {
    if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) bad();
}
function txWrite(string $path,string $raw,bool $replace=false): void {
    if (strlen($raw)>MAX_JOURNAL) bad();
    $tmp=dirname($path).'/.write-'.bin2hex(random_bytes(12));
    $h=fopen($tmp,'xb');
    if ($h===false) bad();
    try {
        if (fwrite($h,$raw)!==strlen($raw)) bad();
        txSync($h);
        fclose($h); $h=null;
        if ($replace) strictPrivateFile($path);
        elseif (txStat($path)!==false) bad();
        if (!rename($tmp,$path)) bad();
    } finally {
        if (is_resource($h)) fclose($h);
        if (txStat($tmp)!==false) unlink($tmp);
    }
}
function txJson(array $v): string {
    return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
}
function txPhase(string $root,string $phase,?string $digest=null): void {
    txWrite($root.'/phase.json',txJson(['schema'=>1,'phase'=>$phase,'journal_sha256'=>$digest]),
        txStat($root.'/phase.json')!==false);
}
function txCopy(string $source,string $dest,array $state,int $mode): void {
    // Source path safety validated by the caller; exclusive create only.
    txAssertOwnedFile($source);
    if ($state['kind']!=='file') bad();
    $in=fopen($source,'rb');
    if ($in===false) bad();
    $out=fopen($dest,'xb');
    if ($out===false) { fclose($in); bad(); }
    $hash=hash_init('sha256'); $size=0;
    try {
        while (!feof($in)) {
            $chunk=fread($in,65536);
            if ($chunk===false || ($chunk==='' && !feof($in))) bad();
            $size+=strlen($chunk);
            if ($size>$state['size'] || fwrite($out,$chunk)!==strlen($chunk)) bad();
            hash_update($hash,$chunk);
        }
        if ($size!==$state['size'] || !hash_equals($state['sha256'],hash_final($hash))
            || !chmod($dest,$mode)) bad();
        txSync($out);
    } finally { fclose($in); fclose($out); }
}
function txName(string $path): string { return hash('sha256',$path); }
function txBackupState(string $root,string $path,array $before): void {
    $copy=$root.'/files/'.txName($path);
    strictPrivateFile($copy);
    $state=inspect($root.'/files',txName($path));
    if (!matches($state,$before)) bad();
}
// Validate every ancestor, record exactly which parent directories were absent.
function txParents(string $app,string $path,int $device,array &$missing): void {
    $parts=explode('/',$path); array_pop($parts);
    $prefix='';
    foreach ($parts as $part) {
        $prefix=$prefix===''?$part:$prefix.'/'.$part;
        $p=$app.'/'.$prefix;
        if (txStat($p)===false) $missing[$prefix]=true;
        else txDir($p,$device);
    }
}
function txPlan(array $plan,array $files,string $app,array $policy,int $device): array {
    if ($plan['review_conflicts']) bad();
    if ($plan['first_bootstrap']) {
        if (($plan['bootstrap_review_verified']??false)!==true) bad();
    } elseif ($plan['unmanaged_review'] || $plan['unmanaged_root_review']) {
        // Future production integration may allow an explicit reviewed preserve list.
        bad();
    }
    $ops=[]; $dirs=[];
    foreach (array_merge($plan['create'],$plan['replace'],$plan['quarantine_candidates'],
        array_keys($plan['bootstrap_quarantine_preimages']??[])) as $path) {
        if (!managedPath($path,$policy) || isset($ops[$path])) bad();
        $before=txState($plan['preimages'][$path]??$plan['bootstrap_quarantine_preimages'][$path]??[]);
        $after=isset($files[$path])?txAfter($files[$path]):['kind'=>'missing'];
        if (txSame($before,$after) || !txSame(inspect($app,$path),$before)) bad();
        if ($before['kind']==='file') txAssertOwnedFile($app.'/'.$path);
        txParents($app,$path,$device,$dirs);
        $ops[$path]=['before'=>$before,'after'=>$after];
    }
    ksort($ops,SORT_STRING);
    $dirs=array_keys($dirs);
    usort($dirs,static fn($a,$b)=>substr_count($a,'/')<=>substr_count($b,'/') ?: strcmp($a,$b));
    return [$ops,$dirs];
}
function txVerifyStageAndLive(string $stage,string $app,array $files,array $ops): void {
    foreach ($files as $path=>$f) {
        if (!matches(inspect($stage,$path),$f) || !txSame(inspect($app,$path),txAfter($f))) bad();
    }
    foreach ($ops as $path=>$op) if (!txSame(inspect($app,$path),$op['after'])) bad();
}
function txInterrupt(?int $after,int $done): void {
    // Sandbox fault injection only. Simulate abrupt termination without unwinding.
    if ($after!==null && $after===$done) exit(75);
}
function txApply(string $root,string $app,string $stage,array $files,array $initialPlan,array $policy,
    callable $replan,int $device,?int $interrupt): void {
    [$ops,$dirs]=txPlan($initialPlan,$files,$app,$policy,$device);
    if (!mkdir($root,0700)) bad();
    foreach (['files','quarantine','scratch'] as $d) if (!mkdir($root.'/'.$d,0700)) bad();
    txDir($root.'/scratch',$device); txDir($root.'/quarantine',$device);
    txPhase($root,'backing_up');
    foreach ($ops as $path=>$op) {
        if (!txSame(inspect($app,$path),$op['before'])) bad();
        if ($op['before']['kind']==='file') {
            txCopy($app.'/'.$path,$root.'/files/'.txName($path),$op['before'],0600);
            txBackupState($root,$path,$op['before']);
        }
    }
    // Recompute the complete approved plan after backup, before any live write.
    $fresh=$replan();
    if ($fresh!==$initialPlan) bad();
    $journal=['schema'=>1,'app_identity'=>txRootId($app),'commit'=>$initialPlan['commit'],
        'manifest_sha256'=>$initialPlan['manifest_sha256'],'review_sha256'=>$initialPlan['review_sha256'],
        'ops'=>$ops,'created_dirs'=>$dirs];
    $raw=txJson($journal); $digest=hash('sha256',$raw);
    txWrite($root.'/journal.json',$raw);
    txPhase($root,'applying',$digest);
    foreach ($dirs as $dir) {
        if (txStat($app.'/'.$dir)!==false || !mkdir($app.'/'.$dir,0755) || !chmod($app.'/'.$dir,0755)) bad();
    }
    $done=0; txInterrupt($interrupt,$done);
    foreach ($ops as $path=>$op) {
        $target=$app.'/'.$path;
        $unexpected=[]; txParents($app,$path,$device,$unexpected);
        if ($unexpected || !txSame(inspect($app,$path),$op['before'])) bad();
        if ($op['before']['kind']==='file') txBackupState($root,$path,$op['before']);
        if ($op['after']['kind']==='missing') {
            $quarantine=$root.'/quarantine/'.txName($path);
            if (txStat($quarantine)!==false || !rename($target,$quarantine)) bad();
        } else {
            $temp=$root.'/scratch/'.txName($path);
            if (!matches(inspect($stage,$path),$files[$path])) bad();
            txCopy($stage.'/'.$path,$temp,$op['after'],octdec($op['after']['mode']));
            if (!txSame(inspect($app,$path),$op['before']) || !rename($temp,$target)) bad();
        }
        if (!txSame(inspect($app,$path),$op['after'])) bad();
        txInterrupt($interrupt,++$done);
    }
    txVerifyStageAndLive($stage,$app,$files,$ops);
    txPhase($root,'applied',$digest);
}
function txRollback(string $root,string $app,array $policy,array $ledger,int $device,?int $interrupt): void {
    foreach (['files','quarantine','scratch'] as $d) privateDir($root.'/'.$d);
    strictPrivateFile($root.'/phase.json'); strictPrivateFile($root.'/journal.json');
    $phase=json_decode(boundedRegular($root.'/phase.json',4096),true,16,JSON_THROW_ON_ERROR);
    $raw=boundedRegular($root.'/journal.json',MAX_JOURNAL); $digest=hash('sha256',$raw);
    if (($phase['schema']??null)!==1 || !in_array($phase['phase']??null,['applying','applied','rolling_back','rolled_back'],true)
        || ($phase['journal_sha256']??null)!==$digest) bad();
    $j=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if (($j['schema']??null)!==1 || ($j['app_identity']??null)!==txRootId($app)
        || ($j['manifest_sha256']??null)!==$ledger['manifest_sha256'] || ($j['commit']??null)!==$ledger['commit']
        || !is_array($j['ops']??null) || count($j['ops'])>2*MAX_FILES
        || !is_array($j['created_dirs']??null)) bad();
    txDir($root.'/scratch',$device);
    $allowedDirs=[];
    // Full preflight: if even one changed path has an unexpected state or backup,
    // stop before restoring any file. Never overwrite unknown post-deploy edits.
    foreach ($j['ops'] as $path=>$op) {
        if (!is_string($path) || !managedPath($path,$policy) || !is_array($op) || !exactKeys($op,['before','after'])) bad();
        $before=txState($op['before']); $after=txState($op['after']);
        if (txSame($before,$after)) bad();
        $actual=inspect($app,$path);
        if (!txSame($actual,$before) && !txSame($actual,$after)) bad();
        if ($before['kind']==='file') txBackupState($root,$path,$before);
        if ($actual['kind']==='file') txAssertOwnedFile($app.'/'.$path);
        $missing=[]; txParents($app,$path,$device,$missing);
        $parent=dirname($path);
        while ($parent!=='.') { $allowedDirs[$parent]=true; $parent=dirname($parent); }
        // Scratch may contain an incomplete copy from a killed process; only its
        // exact transaction-owned name may be cleared before restaging.
        $temp=$root.'/scratch/'.txName($path);
        if (txStat($temp)!==false) txAssertOwnedFile($temp);
    }
    $seen=[];
    foreach ($j['created_dirs'] as $dir) {
        if (!is_string($dir) || !safePath($dir) || !isset($allowedDirs[$dir]) || isset($seen[$dir])
            || protectedPath($dir,$policy)) bad();
        $seen[$dir]=true;
        if (txStat($app.'/'.$dir)!==false) txDir($app.'/'.$dir,$device);
    }
    if ($phase['phase']==='rolled_back') {
        foreach ($j['ops'] as $path=>$op) if (!txSame(inspect($app,$path),$op['before'])) bad();
        return;
    }
    txPhase($root,'rolling_back',$digest);
    $done=0; txInterrupt($interrupt,$done);
    foreach (array_reverse($j['ops'],true) as $path=>$op) {
        $before=$op['before']; $after=$op['after']; $target=$app.'/'.$path;
        $temp=$root.'/scratch/'.txName($path);
        if (txStat($temp)!==false) { txAssertOwnedFile($temp); if (!unlink($temp)) bad(); }
        $actual=inspect($app,$path);
        if (txSame($actual,$before)) continue;
        if (!txSame($actual,$after)) bad();
        $missing=[]; txParents($app,$path,$device,$missing); if ($missing) bad();
        if ($before['kind']==='missing') {
            if (!unlink($target)) bad();
        } else {
            txBackupState($root,$path,$before);
            txCopy($root.'/files/'.txName($path),$temp,$before,octdec($before['mode']));
            if (!txSame(inspect($app,$path),$after) || !rename($temp,$target)) bad();
        }
        if (!txSame(inspect($app,$path),$before)) bad();
        txInterrupt($interrupt,++$done);
    }
    foreach (array_reverse($j['created_dirs']) as $dir) {
        $p=$app.'/'.$dir;
        if (txStat($p)!==false) {
            txDir($p,$device);
            // Only remove directories known absent before deployment, if empty.
            if (!rmdir($p)) bad();
        }
    }
    foreach ($j['ops'] as $path=>$op) if (!txSame(inspect($app,$path),$op['before'])) bad();
    txPhase($root,'rolled_back',$digest);
}
