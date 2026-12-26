<?php
declare(strict_types=1);
// Deliberately restricted to synthetic fixture trees. No production entrypoint.
if (PHP_SAPI !== 'cli') exit(64);
umask(0077);
ini_set('display_errors','0');
ini_set('log_errors','0');
require __DIR__.'/runtime-validation.php';
require __DIR__.'/request-validation.php';
require __DIR__.'/private-release-state.php';
require __DIR__.'/overlay-planning.php';
require __DIR__.'/overlay-transaction.php';

function rehearsalLock(string $p) {
    $s=strictPrivateFile($p);
    $h=fopen($p,'r+b');
    if ($h===false || !flock($h,LOCK_EX|LOCK_NB)) bad();
    $opened=fstat($h);
    if ($opened===false || $opened['ino']!==$s['ino'] || $opened['dev']!==$s['dev']) bad();
    return $h;
}
$deploy=null; $application=null;
try {
    $o=getopt('', ['sandbox-root:','apply','rollback','interrupt-after:','max-private-kib:']);
    if (!is_string($o['sandbox-root']??null) || (isset($o['apply'])===isset($o['rollback']))) bad();
    $sandbox=privateDir($o['sandbox-root']);
    $marker=$sandbox.'/.pgbt-overlay-fixture';
    strictPrivateFile($marker);
    if (boundedRegular($marker,128)!=="PGBT_OVERLAY_FIXTURE_V1\n") bad();
    $app=privateDir($sandbox.'/app'); $private=privateDir($sandbox.'/private');
    $device=txRootId($app)['dev'];
    txDir($app,$device);
    $control=privateDir($private.'/control'); $state=privateDir($private.'/state');
    $backups=privateDir($private.'/backups');
    $deploy=rehearsalLock($state.'/deploy.lock');
    strictPrivateFile($state.'/application.pause');
    if (boundedRegular($state.'/application.pause',128)!=="sandbox-paused\n") bad();
    $application=rehearsalLock($state.'/application.lock');
    $ledgerPath=$state.'/request-ledger.json';
    strictPrivateFile($ledgerPath);
    $ledger=readLedger($ledgerPath);
    if ($ledger['status']!=='prepared_local') bad();
    $root=$backups.'/overlay-'.$ledger['request_id'];
    $policy=jsonFile(__DIR__.'/runtime-policy.json');
    $interrupt=null;
    if (isset($o['interrupt-after'])) {
        if (!is_string($o['interrupt-after']) || !preg_match('/\A[0-9]{1,6}\z/D',$o['interrupt-after'])) bad();
        $interrupt=(int)$o['interrupt-after'];
    }
    if (isset($o['rollback'])) {
        txRollback(privateDir($root),$app,$policy,$ledger,$device,$interrupt);
        echo "REHEARSAL ROLLED BACK\n";
    } else {
        if (txStat($root)!==false) bad();
        $cap=$o['max-private-kib']??'4194304';
        if (!is_string($cap) || !preg_match('/\A[1-9][0-9]{0,6}\z/D',$cap) || (int)$cap>4194304) bad();
        $staging=privateDir($private.'/staging');
        $prepared=privateDir($staging.'/verified-'.$ledger['request_id']);
        $stage=privateDir($prepared.'/runtime');
        $key=$control.'/deploy-signing-public.pem';
        foreach ([$key,$prepared.'/request.json',$prepared.'/request.sig',$prepared.'/manifest.json'] as $p) strictPrivateFile($p);
        $r=authenticatedRequest(boundedRegular($prepared.'/request.json',MAX_REQUEST_BYTES),
            boundedRegular($prepared.'/request.sig',MAX_SIGNATURE_BYTES),boundedRegular($key,8192),time());
        if (!str_starts_with($r['tag'],'fixture-') || $r['request_id']!==$ledger['request_id']
            || $r['sequence']!==$ledger['highest_sequence'] || $r['commit']!==$ledger['commit']
            || $r['manifest_sha256']!==$ledger['manifest_sha256']) bad();
        [, $files]=validateManifest(boundedRegular($prepared.'/manifest.json',MAX_MANIFEST),$r,$policy);
        $prior=$control.'/previous-manifest.json';
        $review=$control.'/bootstrap-review.json';
        if (txStat($prior)!==false) {
            strictPrivateFile($prior);
            if (txStat($review)!==false) bad();
            $review=null;
        } else { $prior=null; strictPrivateFile($review); }
        $approval=$control.'/overlay-approval.json';
        $replan=static function() use ($app,$stage,$prepared,$r,$policy,$prior,$review,$approval): array {
            $p=buildOverlayPlan($app,$stage,$prepared.'/manifest.json',$r['manifest_sha256'],$r['commit'],$policy,$prior,$review);
            strictPrivateFile($approval);
            $a=json_decode(boundedRegular($approval,4096),true,16,JSON_THROW_ON_ERROR);
            if (!is_array($a) || !exactKeys($a,['schema','request_id','plan_sha256'])
                || $a['schema']!==1 || $a['request_id']!==$r['request_id']
                || $a['plan_sha256']!==hash('sha256',txJson($p))) bad();
            return $p;
        };
        $plan=$replan();
        [$ops,]=txPlan($plan,$files,$app,$policy,$device);
        $cost=2*MAX_JOURNAL; $largest=0;
        foreach ($ops as $op) {
            $cost+=($op['before']['size']??0)+16384;
            $largest=max($largest,$op['after']['size']??0,$op['before']['size']??0);
        }
        budget($private,$cost+$largest,(int)$cap*1024);
        txApply($root,$app,$stage,$files,$plan,$policy,$replan,$device,$interrupt);
        echo "REHEARSAL APPLIED (fixture only)\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR,"Overlay rehearsal rejected; review private journal.\n");
    exit(1);
} finally {
    if (is_resource($application)) fclose($application);
    if (is_resource($deploy)) fclose($deploy);
}
