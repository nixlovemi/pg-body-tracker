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
    return verifiedOverlay($private,$app,$ledger,$policy,false);
}
function verifiedOverlay(string $private,string $app,array $ledger,array $policy,bool $production): array {
    if ($ledger['status']!==($production?'prepared':'prepared_local')) bad();
    $control=privateDir($private.'/control');
    $staging=privateDir($private.'/staging');
    $prepared=privateDir($staging.'/verified-'.$ledger['request_id']);
    $stage=privateDir($prepared.'/runtime');
    $key=$control.'/deploy-signing-public.pem';
    foreach ([$key,$prepared.'/request.json',$prepared.'/request.sig',$prepared.'/manifest.json'] as $p) strictPrivateFile($p);
    $r=authenticatedRequest(boundedRegular($prepared.'/request.json',MAX_REQUEST_BYTES),
        boundedRegular($prepared.'/request.sig',MAX_SIGNATURE_BYTES),boundedRegular($key,8192),time());
    if (str_starts_with($r['tag'],'fixture-')===$production || $r['request_id']!==$ledger['request_id']
        || $r['sequence']!==$ledger['highest_sequence'] || $r['commit']!==$ledger['commit']
        || $r['manifest_sha256']!==$ledger['manifest_sha256']) bad();
    [, $files]=validateManifest(boundedRegular($prepared.'/manifest.json',MAX_MANIFEST),$r,$policy);
    $prior=$control.'/previous-manifest.json';
    $review=$control.'/bootstrap-review.json';
    if (txStat($prior)!==false) {
        strictPrivateFile($prior);
        if (!$production && txStat($review)!==false) bad();
        if ($production) {
            $receipt=$private.'/state/current-release.json';
            strictPrivateFile($receipt);
            $previous=json_decode(boundedRegular($receipt,4096),true,16,JSON_THROW_ON_ERROR);
            if (!is_array($previous) || !isSha($previous['manifest_sha256']??null)
                || !hash_equals($previous['manifest_sha256'],hash_file('sha256',$prior))) bad();
        }
        $review=null;
    } else { if ($production && txStat($private.'/state/current-release.json')!==false) bad(); $prior=null; strictPrivateFile($review); }
    $approval=$control.'/overlay-approval.json';
    $draftPlan=static fn()=>buildOverlayPlan($app,$stage,$prepared.'/manifest.json',$r['manifest_sha256'],$r['commit'],$policy,$prior,$review);
    $replan=static function() use ($draftPlan,$r,$approval): array {
        $p=$draftPlan();
        strictPrivateFile($approval);
        $a=json_decode(boundedRegular($approval,4096),true,16,JSON_THROW_ON_ERROR);
        if (!is_array($a) || !exactKeys($a,['schema','request_id','plan_sha256'])
            || $a['schema']!==1 || $a['request_id']!==$r['request_id']
            || $a['plan_sha256']!==hash('sha256',txJson($p))) bad();
        return $p;
    };
    return ['request'=>$r,'files'=>$files,'stage'=>$stage,'replan'=>$replan,'draft_plan'=>$draftPlan];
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
