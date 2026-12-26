<?php
declare(strict_types=1);

// Polling only stages authenticated packages; never invokes an executor.
function pollingEligible(array $ledger): bool {
    return in_array($ledger['status'],['idle','resolved'],true);
}
function pollCursor(string $state): ?string {
    $path=$state.'/poll-ref.json';
    if (!file_exists($path) && !is_link($path)) return null;
    strictPrivateFile($path);
    $v=json_decode(boundedRegular($path,4096),true,16,JSON_THROW_ON_ERROR);
    if (!is_array($v) || !exactKeys($v,['schema','ref']) || $v['schema']!==1 || !isSha($v['ref'],40)) bad();
    return $v['ref'];
}
function pollRefIsNew(?string $previous,string $ref): bool {
    if (!isSha($ref,40) || ($previous!==null && !isSha($previous,40))) bad();
    return $previous!==$ref;
}
// Reuse the same atomic private writer as overlay/ledger; caller holds deploy lock.
function rememberPollRef(string $state,string $ref): void {
    if (!isSha($ref,40)) bad();
    $path=$state.'/poll-ref.json';
    txWrite($path,txJson(['schema'=>1,'ref'=>$ref]),txStat($path)!==false);
}
function pollReserveUuid(string $state,array $request): void {
    $seen=privateDir($state.'/seen-requests');
    if (!validRequestId($request['request_id'])) bad();
    $path=$seen.'/'.$request['request_id'].'.json';
    // UUID tombstones persist independently of artifact retention.
    txWrite($path,txJson(['schema'=>1,'sequence'=>$request['sequence'],'commit'=>$request['commit'],
        'manifest_sha256'=>$request['manifest_sha256']]));
}
// Fixed-size private routine logging; never write exception messages, URLs, paths,
// IDs, SQL, request bodies or credentials. Caller holds deployment lock.
function pollLog(string $logs,string $event,int $limit=1048576): void {
    if (!in_array($event,['staged','rejected','blocked','poll-error'],true) || $limit<128 || $limit>1048576) bad();
    $logs=privateDir($logs);
    $path=$logs.'/poll.log';
    $line=gmdate('Y-m-d\TH:i:s\Z').' '.$event."\n";
    for ($i=0;$i<=4;$i++) {
        $p=$path.($i?'.'.$i:'');
        if (txStat($p)!==false) {
            $s=strictPrivateFile($p);
            if ($s['size']>$limit) bad();
        }
    }
    $s=txStat($path);
    if ($s!==false && $s['size']+strlen($line)>$limit) {
        if (txStat($path.'.4')!==false && !unlink($path.'.4')) bad();
        for ($i=3;$i>=0;$i--) {
            $from=$path.($i?'.'.$i:'');
            if (txStat($from)!==false && !rename($from,$path.'.'.($i+1))) bad();
        }
        $s=false;
    }
    if ($s===false) txWrite($path,$line);
    else {
        $h=fopen($path,'ab');
        if ($h===false) bad();
        try {
            $opened=fstat($h);
            if ($opened===false || $opened['ino']!==$s['ino'] || $opened['dev']!==$s['dev']
                || fwrite($h,$line)!==strlen($line)) bad();
            txSync($h);
        } finally { fclose($h); }
    }
}
