<?php
declare(strict_types=1);

// Private retention planner/executor primitives, not a cron or public endpoint.
// Caller holds deployment lock; inventory comes from reviewed private history.
function retentionCandidates(array $history,?string $active,int $now): array {
    if (count($history)>10000 || ($active!==null && !validRequestId($active))) bad();
    $seen=[]; $seq=[]; $success=[];
    foreach ($history as $r) {
        if (!is_array($r) || !exactKeys($r,['request_id','sequence','status','finished_at','archive_sha256','archive_restored'])
            || !validRequestId($r['request_id']) || isset($seen[$r['request_id']])
            || !is_int($r['sequence']) || $r['sequence']<1 || isset($seq[$r['sequence']])
            || !in_array($r['status'],['succeeded','failed','unresolved'],true)
            || !is_int($r['finished_at']) || $r['finished_at']<1 || $r['finished_at']>$now
            || !is_bool($r['archive_restored']) || ($r['archive_sha256']!==null && !isSha($r['archive_sha256']))) bad();
        $seen[$r['request_id']]=true; $seq[$r['sequence']]=true;
        if ($r['status']==='succeeded') $success[]=$r;
    }
    if ($active!==null && !isset($seen[$active])) bad();
    usort($success,static fn($a,$b)=>$b['sequence']<=>$a['sequence']);
    $out=[];
    // Retain the newest two successful releases, active request, all failures
    // and unresolved incidents, and everything less than seven days old.
    foreach (array_slice($success,2) as $r)
        if ($r['request_id']!==$active && $r['finished_at']<=$now-7*86400
            && isSha($r['archive_sha256']) && $r['archive_restored']) $out[]=$r['request_id'];
    return $out;
}
function retentionTree(string $root,array &$paths,int &$count,int $device): void {
    $s=txStat($root);
    if ($s===false || ++$count>250000 || $s['uid']!==posix_geteuid() || $s['dev']!==$device) bad();
    $kind=$s['mode']&0170000;
    if ($kind===0040000) {
        if (($s['mode']&07777)!==0700) bad();
        $items=scandir($root);
        if ($items===false) bad();
        foreach ($items as $item) if ($item!=='.' && $item!=='..') retentionTree($root.'/'.$item,$paths,$count,$device);
    } elseif ($kind!==0100000 || $s['nlink']!==1 || ($s['mode']&07000)) bad();
    $paths[]=[$root,$kind,$s['ino'],$s['dev']];
}
function pruneRetired(string $private,array $history,?string $active,int $now): int {
    $private=privateDir($private); $device=txRootId($private)['dev'];
    $staging=privateDir($private.'/staging'); $backups=privateDir($private.'/backups');
    $candidates=retentionCandidates($history,$active,$now);
    $paths=[]; $count=0;
    // Validate every candidate subtree first. No globs, no unknown directories,
    // no incoming, locks, ledger, live application, logs or initial FTP backup.
    foreach ($candidates as $id)
        foreach ([$staging.'/verified-'.$id,$backups.'/overlay-'.$id] as $root)
            if (txStat($root)!==false) retentionTree($root,$paths,$count,$device);
    foreach ($paths as [$path,$kind,$ino,$dev]) {
        $s=txStat($path);
        if ($s===false || ($s['mode']&0170000)!==$kind || $s['ino']!==$ino || $s['dev']!==$dev) bad();
        if ($kind===0040000) { if (!rmdir($path)) bad(); }
        elseif (!unlink($path)) bad();
    }
    return count($paths);
}
