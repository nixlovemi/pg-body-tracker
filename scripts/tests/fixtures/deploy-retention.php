<?php
declare(strict_types=1);
umask(0077);
$base=dirname(__DIR__,2).'/deploy/';
foreach (['runtime-validation','request-validation','private-release-state','overlay-transaction','retention'] as $f)
    require $base.$f.'.php';
function check(bool $v): void { if (!$v) throw new LogicException('fixture assertion failed'); }
$root=$argv[1]; $now=1800000000;
foreach (['staging','backups','state'] as $d) mkdir($root.'/'.$d,0700);
file_put_contents($root.'/state/deploy.lock','permanent');
$history=[]; $ids=[];
for ($i=1;$i<=7;$i++) {
    $id=sprintf('11111111-1111-4111-8111-%012d',$i); $ids[$i]=$id;
    $history[]=['request_id'=>$id,'sequence'=>$i,'status'=>$i===2?'failed':($i===3?'unresolved':'succeeded'),
        'finished_at'=>$i===4?$now-100:$now-9*86400,'archive_sha256'=>str_repeat('a',64),'archive_restored'=>$i!==5];
    mkdir($root.'/staging/verified-'.$id,0700);
    file_put_contents($root.'/staging/verified-'.$id.'/manifest.json','fixture');
    mkdir($root.'/backups/overlay-'.$id,0700);
    file_put_contents($root.'/backups/overlay-'.$id.'/journal.json','fixture');
}
mkdir($root.'/backups/initial-ftp',0700);
file_put_contents($root.'/backups/initial-ftp/backup','keep');
check(retentionCandidates($history,$ids[7],$now)===[$ids[1]]);
$link=$root.'/staging/verified-'.$ids[1].'/unsafe';
symlink($root.'/state/deploy.lock',$link);
try { pruneRetired($root,$history,$ids[7],$now); throw new LogicException('symlink accepted'); } catch (RuntimeException $e) {}
check(is_file($root.'/backups/overlay-'.$ids[1].'/journal.json'));
unlink($link);
check(pruneRetired($root,$history,$ids[7],$now)===4);
check(pruneRetired($root,$history,$ids[7],$now)===0);
for ($i=2;$i<=7;$i++) {
    check(is_file($root.'/staging/verified-'.$ids[$i].'/manifest.json'));
    check(is_file($root.'/backups/overlay-'.$ids[$i].'/journal.json'));
}
check(is_file($root.'/backups/initial-ftp/backup') && is_file($root.'/state/deploy.lock'));
echo "fixture ok\n";
