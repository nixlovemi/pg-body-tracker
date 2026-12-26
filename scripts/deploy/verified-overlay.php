<?php
declare(strict_types=1);
// Shared authenticated preparation and approved overlay context. Caller owns locks.
function rehearsalLock(string $p) {
    $s=strictPrivateFile($p);
    $h=fopen($p,'r+b');
    if ($h===false || !flock($h,LOCK_EX|LOCK_NB)) bad();
    $opened=fstat($h);
    if ($opened===false || $opened['ino']!==$s['ino'] || $opened['dev']!==$s['dev']) bad();
    return $h;
}
function verifiedFixtureOverlay(string $private,string $app,array $ledger,array $policy): array {
    $control=privateDir($private.'/control');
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
    return ['request'=>$r,'files'=>$files,'stage'=>$stage,'replan'=>$replan];
}
function approvedOverlayPlan(string $private,string $app,array $context,array $policy,int $device,int $cap): array {
    $files=$context['files']; $replan=$context['replan'];
    $plan=$replan();
    [$ops,]=txPlan($plan,$files,$app,$policy,$device);
    $cost=2*MAX_JOURNAL; $largest=0;
    foreach ($ops as $op) {
        $cost+=($op['before']['size']??0)+16384;
        $largest=max($largest,$op['after']['size']??0,$op['before']['size']??0);
    }
    budget($private,$cost+$largest,(int)$cap*1024);
    return [$plan,$replan];
}
