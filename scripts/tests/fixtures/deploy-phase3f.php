<?php
declare(strict_types=1);
umask(0077);
$base=dirname(__DIR__,2).'/deploy/';
foreach (['runtime-validation','request-validation','private-release-state','overlay-transaction','lifecycle','retention','retention-history'] as $f) require $base.$f.'.php';
require dirname(__DIR__,3).'/app/Support/DeploymentStatus.php';
function check(bool $v): void { if (!$v) throw new LogicException('fixture assertion failed'); }
$root=$argv[1]; $state=$root.'/state'; $control=$root.'/control'; $app=$argv[2];
foreach (['state','control','state/history','state/restore-attestations','staging','backups'] as $d) mkdir($root.'/'.$d,0700);
file_put_contents($state.'/deploy.lock','');
$token=str_repeat('a',64); file_put_contents($control.'/status-token',$token."\n");
$now=1800000000; $ids=[];
for ($i=1;$i<=4;$i++) {
    $id=sprintf('11111111-1111-4111-8111-%012d',$i); $ids[$i]=$id;
    $manifest='fixture-manifest-'.$i;
    $ledger=['schema'=>1,'status'=>'prepared','highest_sequence'=>$i,'request_id'=>$id,
        'commit'=>str_repeat('b',40),'manifest_sha256'=>hash('sha256',$manifest)];
    recordReleaseSuccess($state,$ledger,$now-9*86400);
    lifecycleRecord($state.'/lifecycle-'.$id.'.json',$ledger,'succeeded',false,false,'v'.$i);
    mkdir($root.'/staging/verified-'.$id,0700); file_put_contents($root.'/staging/verified-'.$id.'/manifest.json','fixture');
    mkdir($root.'/backups/overlay-'.$id,0700); file_put_contents($root.'/backups/overlay-'.$id.'/journal.json','fixture');
    if ($i===1) txWrite($state.'/restore-attestations/'.$id.'.json',txJson(['schema'=>1,'request_id'=>$id,'sequence'=>$i,
        'manifest_sha256'=>$ledger['manifest_sha256'],'archive_sha256'=>str_repeat('f',64),'restored_at'=>$now-8*86400,'restored'=>true]));
}
$ledger['status']='resolved';
txWrite($state.'/request-ledger.json',txJson($ledger));
txWrite($control.'/previous-manifest.json',$manifest);
txWrite($state.'/current-release.json',txJson(['schema'=>1,'request_id'=>$id,'commit'=>$ledger['commit'],
    'manifest_sha256'=>$ledger['manifest_sha256'],'tag'=>'v4']));
$history=releaseRetentionHistory($state,$ledger,$now);
check(retentionCandidates($history,$id,$now)===[$ids[1]]);
check(pruneRetired($root,$history,$id,$now)===4);
check(pruneRetired($root,$history,$id,$now)===0);
check(is_file($state.'/history/'.$ids[1].'.json'));
check(is_file($root.'/staging/verified-'.$ids[2].'/manifest.json'));
$read=fn($t)=>\App\Support\DeploymentStatus::read($root,$app,$t);
$publicTag=fn()=>\App\Support\DeploymentStatus::publishedTag($root,$app);
check(\App\Support\DeploymentStatus::publishedTag(null,$app)===null);
check($read(str_repeat('b',64))===null);
check($read($token)['ready']===true && $read($token)['request_id']===$ids[4]);
check($publicTag()==='v4');
unlink($control.'/status-token');
check($publicTag()==='v4');
file_put_contents($control.'/status-token',$token."\n");
txWrite($state.'/application.pause',"deployment-paused\n");
check($read($token)['ready']===false);
check($publicTag()===null);
unlink($state.'/application.pause');
file_put_contents($app.'/.pgbt-maintenance','maintenance');
check($read($token)['ready']===false);
check($publicTag()===null);
unlink($app.'/.pgbt-maintenance');
$lock=fopen($state.'/deploy.lock','rb'); flock($lock,LOCK_EX);
try { $read($token); throw new LogicException('status ignored exclusive lock'); } catch (RuntimeException $e) {}
check($publicTag()===null);
fclose($lock);
$ledger['status']='prepared'; txWrite($state.'/request-ledger.json',txJson($ledger),true);
check($read($token)['ready']===false);
check($publicTag()===null);
try { releaseRetentionHistory($state,$ledger,$now); throw new LogicException('retention accepted unresolved ledger'); } catch (RuntimeException $e) {}
$ledger['status']='resolved';
unlink($state.'/history/'.$ids[2].'.json');
try { releaseRetentionHistory($state,$ledger,$now); throw new LogicException('retention accepted history gap'); } catch (RuntimeException $e) {}
echo "fixture ok\n";
