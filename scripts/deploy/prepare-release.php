<?php
declare(strict_types=1);
// Private operator/cron candidate. Prepares only, never executes code or mutates the live app.
if (PHP_SAPI !== 'cli') exit(64);
umask(0077);
ini_set('display_errors','0');
ini_set('log_errors','0');
require __DIR__.'/runtime-validation.php';
require __DIR__.'/request-validation.php';
require __DIR__.'/stage-archive.php';
require __DIR__.'/fetch-release.php';

require __DIR__.'/private-release-state.php';
require __DIR__.'/overlay-transaction.php';
require __DIR__.'/polling.php';

$lock=null; $reserved=false; $request=null; $ledgerPath=null; $poll=false; $logs=null;
try {
    $opts=getopt('', ['private-root:','app-root:','fetch','local-input','poll','max-private-kib:']);
    if (!is_string($opts['private-root']??null) || !is_string($opts['app-root']??null)
        || (isset($opts['fetch'])===isset($opts['local-input']))) bad();
    $poll=isset($opts['poll']);
    if ($poll && !isset($opts['fetch'])) bad();
    $private=privateDir($opts['private-root']);
    $app=realpath($opts['app-root']);
    if ($app===false || $app==='/' || $private==='/' || under($private,$app) || under($app,$private)) bad();
    $control=privateDir($private.'/control'); $state=privateDir($private.'/state');
    $staging=privateDir($private.'/staging');
    $capKib=$opts['max-private-kib']??'4194304';
    if (!is_string($capKib) || !preg_match('/\A[1-9][0-9]{0,6}\z/D',$capKib)
        || (int)$capKib>4194304) bad();
    $cap=(int)$capKib*1024;
    $lockPath=$state.'/deploy.lock';
    $st=strictPrivateFile($lockPath);
    $lock=fopen($lockPath,'r+b');
    if ($lock===false || !flock($lock,LOCK_EX|LOCK_NB)) bad();
    $opened=fstat($lock);
    if ($opened===false || $opened['ino']!==$st['ino'] || $opened['dev']!==$st['dev']) bad();
    $ledgerPath=$state.'/request-ledger.json';
    strictPrivateFile($ledgerPath);
    $ledger=readLedger($ledgerPath);
    if ($poll) {
        $enable=$control.'/poll.enabled';
        strictPrivateFile($enable);
        if (boundedRegular($enable,128)!=="prepare-only-v1\n") bad();
        $logs=privateDir($private.'/logs');
        privateDir($state.'/seen-requests');
        // Current in-progress or unresolved request: no network, no replay.
        if (!pollingEligible($ledger)) { echo "POLL BLOCKED BY EXISTING REQUEST\n"; exit(0); }
    } elseif (!pollingEligible($ledger)) bad();
    $keyPath=$control.'/deploy-signing-public.pem';
    strictPrivateFile($keyPath);
    $key=boundedRegular($keyPath,8192);
    $policy=jsonFile(__DIR__.'/runtime-policy.json');
    $incoming=$staging.'/incoming';
    budget($private,4*1024**2,$cap);
    if (isset($opts['fetch'])) {
        if ($poll) {
            // Incoming from any earlier interrupted/rejected/prepared request
            // remains evidence until an explicit recovery/cleanup decision.
            if (txStat($incoming)!==false) { echo "POLL BLOCKED BY INCOMING STATE\n"; exit(0); }
            $ref=resolveRequestRef($staging);
            if (!pollRefIsNew(pollCursor($state),$ref)) { echo "POLL NO CHANGE\n"; exit(0); }
            // Reserve the ref before downloading; a kill never replays it.
            rememberPollRef($state,$ref);
            if (!mkdir($incoming,0700)) bad();
        } else {
            if (!mkdir($incoming,0700)) bad();
            $ref=resolveRequestRef($incoming);
        }
        $base='https://raw.githubusercontent.com/'.REQUEST_REPOSITORY.'/'.$ref.'/';
        downloadPublic($base.'request.json',$incoming.'/request.json',MAX_REQUEST_BYTES);
        downloadPublic($base.'request.sig',$incoming.'/request.sig',MAX_SIGNATURE_BYTES);
    } else privateDir($incoming);
    foreach (['request.json','request.sig'] as $name) strictPrivateFile($incoming.'/'.$name);
    $raw=boundedRegular($incoming.'/request.json',MAX_REQUEST_BYTES);
    $sig=boundedRegular($incoming.'/request.sig',MAX_SIGNATURE_BYTES);
    $request=authenticatedRequest($raw,$sig,$key,time());
    assertNextRequest($ledger,$request);
    if (isset($opts['fetch'])) {
        if (resolveTag($request['tag'],$incoming)!==$request['commit']) bad();
        $sizes=getReleaseAssets($request,$incoming);
        budget($private,$sizes['manifest.json'],$cap);
        downloadPublic(releaseUrl($request['tag'],'manifest.json'),$incoming.'/manifest.json',$sizes['manifest.json']);
        if (filesize($incoming.'/manifest.json')!==$sizes['manifest.json']) bad();
    }
    strictPrivateFile($incoming.'/manifest.json');
    $manifestRaw=boundedRegular($incoming.'/manifest.json',MAX_MANIFEST);
    [$manifest,$files]=validateManifest($manifestRaw,$request,$policy);
    // Reserve projected file data, conservative block overhead and filesystem headroom.
    $expansion=$manifest['archive']['expanded_size']+count($files)*8192;
    if (isset($opts['fetch'])) {
        if ($sizes['runtime.tar.gz']!==$manifest['archive']['size']) bad();
        budget($private,$manifest['archive']['size']+$expansion,$cap);
        downloadPublic(releaseUrl($request['tag'],'runtime.tar.gz'),$incoming.'/runtime.tar.gz',$manifest['archive']['size']);
        if (resolveTag($request['tag'],$incoming)!==$request['commit'] || resolveRequestRef($incoming)!==$ref) bad();
    }
    $archive=$incoming.'/runtime.tar.gz';
    $archiveStat=strictPrivateFile($archive);
    if ($archiveStat['size']!==$manifest['archive']['size']
        || !hash_equals($manifest['archive']['sha256'],hash_file('sha256',$archive))) bad();
    authenticatedRequest($raw,$sig,$key,time());
    budget($private,$expansion,$cap);
    $target=$staging.'/verified-'.$request['request_id'];
    if (file_exists($target) || is_link($target)) bad();
    // Reserve sequence before any extraction. Interrupted/failed state cannot auto-retry.
    if ($poll) pollReserveUuid($state,$request);
    persistLedger($ledgerPath,$request,'preparing');
    $reserved=true;
    if (!mkdir($target,0700)) bad();
    extractVerifiedArchive($archive,$target.'/runtime',$files);
    foreach (['request.json'=>$raw,'request.sig'=>$sig,'manifest.json'=>$manifestRaw] as $name=>$bytes) {
        $out=fopen($target.'/'.$name,'xb');
        if ($out===false) bad();
        try { if (fwrite($out,$bytes)!==strlen($bytes) || !fflush($out)) bad(); }
        finally { fclose($out); }
    }
    budget($private,0,$cap);
    authenticatedRequest($raw,$sig,$key,time());
    persistLedger($ledgerPath,$request,isset($opts['fetch'])?'prepared':'prepared_local');
    $reserved=false;
    if ($poll) pollLog($logs,'staged');
    // IDs are intentionally not echoed: keep status minimal and private.
    echo "PREPARED (no deployment authorized)\n";
} catch (Throwable $error) {
    if ($reserved) {
        try { persistLedger($ledgerPath,$request,'rejected'); } catch (Throwable $ignored) {}
    }
    if ($poll && $logs!==null && is_resource($lock)) { try { pollLog($logs,'rejected'); } catch (Throwable $ignored) {} }
    fwrite(STDERR,"Preparation rejected; review private state.\n");
    exit(1);
} finally {
    if (is_resource($lock)) fclose($lock);
}
