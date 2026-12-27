<?php
declare(strict_types=1);

// All calls hold the permanent exclusive deployment lock. Success records are
// append-only, independent of artifact pruning; unknown/failed trees stay intact.
function recordReleaseSuccess(string $state,array $ledger,int $now): void {
    $dir=privateDir($state.'/history');
    if ($ledger['status']!=='prepared' || !validRequestId($ledger['request_id']) || $now<1) bad();
    txWrite($dir.'/'.$ledger['request_id'].'.json',txJson([
        'schema'=>1,'request_id'=>$ledger['request_id'],'sequence'=>$ledger['highest_sequence'],
        'commit'=>$ledger['commit'],'manifest_sha256'=>$ledger['manifest_sha256'],'finished_at'=>$now,
    ]));
}
function retentionRead(string $path): array {
    strictPrivateFile($path);
    $v=json_decode(boundedRegular($path,4096),true,16,JSON_THROW_ON_ERROR);
    if (!is_array($v)) bad();
    return $v;
}
function releaseRetentionHistory(string $state,array $ledger,int $now): array {
    // Never prune while a request is processing, awaiting review or unresolved.
    if ($ledger['status']!=='resolved') bad();
    $dir=privateDir($state.'/history');
    $attest=privateDir($state.'/restore-attestations');
    $records=[]; $names=scandir($dir);
    if ($names===false || count($names)>10002) bad();
    foreach ($names as $name) {
        if ($name==='.' || $name==='..') continue;
        $id=substr($name,0,-5);
        if (!str_ends_with($name,'.json') || !validRequestId($id)) bad();
        $r=retentionRead($dir.'/'.$name);
        if (!exactKeys($r,['schema','request_id','sequence','commit','manifest_sha256','finished_at'])
            || $r['schema']!==1 || $r['request_id']!==$id || !is_int($r['sequence'])
            || $r['sequence']<1 || $r['sequence']>$ledger['highest_sequence']
            || !isSha($r['commit'],40) || !isSha($r['manifest_sha256'])
            || !is_int($r['finished_at']) || $r['finished_at']<1 || $r['finished_at']>$now) bad();
        $life=retentionRead($state.'/lifecycle-'.$id.'.json');
        if (($life['schema']??null)!==1 || ($life['phase']??null)!=='succeeded'
            || ($life['request_id']??null)!==$id || ($life['commit']??null)!==$r['commit']
            || ($life['manifest_sha256']??null)!==$r['manifest_sha256']) bad();
        if ($id===$ledger['request_id'] && ($r['sequence']!==$ledger['highest_sequence']
            || $r['commit']!==$ledger['commit'] || $r['manifest_sha256']!==$ledger['manifest_sha256'])) bad();
        $archive=null; $restored=false;
        if (txStat($attest.'/'.$name)!==false) {
            $a=retentionRead($attest.'/'.$name);
            if (!exactKeys($a,['schema','request_id','sequence','manifest_sha256','archive_sha256','restored_at','restored'])
                || $a['schema']!==1 || $a['request_id']!==$id || $a['sequence']!==$r['sequence']
                || $a['manifest_sha256']!==$r['manifest_sha256'] || !isSha($a['archive_sha256'])
                || $a['restored']!==true || !is_int($a['restored_at'])
                || $a['restored_at']<$r['finished_at'] || $a['restored_at']>$now) bad();
            $archive=$a['archive_sha256']; $restored=true;
        }
        $records[]=['request_id'=>$id,'sequence'=>$r['sequence'],'status'=>'succeeded',
            'finished_at'=>$r['finished_at'],'archive_sha256'=>$archive,'archive_restored'=>$restored];
    }
    // Require a continuous recorded sequence for all resolved releases. A gap is
    // an incident or an older installation needing explicit history reconciliation.
    if (count($records)!==$ledger['highest_sequence']) bad();
    $seq=array_column($records,'sequence'); sort($seq,SORT_NUMERIC);
    if ($seq!==range(1,$ledger['highest_sequence'])) bad();
    return $records;
}
