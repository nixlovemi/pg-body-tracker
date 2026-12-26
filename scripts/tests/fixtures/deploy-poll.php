<?php
declare(strict_types=1);
umask(0077);
$base=dirname(__DIR__,2).'/deploy/';
foreach (['runtime-validation','request-validation','private-release-state','overlay-transaction','polling'] as $f)
    require $base.$f.'.php';
function check(bool $v): void { if (!$v) throw new LogicException('fixture assertion failed'); }
$root=$argv[1];
mkdir($root.'/seen-requests',0700); mkdir($root.'/logs',0700);
check(pollCursor($root)===null);
$a=str_repeat('a',40); $b=str_repeat('b',40);
check(pollRefIsNew(null,$a));
rememberPollRef($root,$a);
check(!pollRefIsNew(pollCursor($root),$a));
check(pollRefIsNew(pollCursor($root),$b));
rememberPollRef($root,$b);
check(pollCursor($root)===$b);
foreach (['prepared','prepared_local','preparing','rejected'] as $status) check(!pollingEligible(['status'=>$status]));
foreach (['idle','resolved'] as $status) check(pollingEligible(['status'=>$status]));
$r=['request_id'=>'11111111-1111-4111-8111-111111111111','sequence'=>1,'commit'=>$a,'manifest_sha256'=>str_repeat('c',64)];
pollReserveUuid($root,$r);
$r['sequence']=2;
try { pollReserveUuid($root,$r); throw new LogicException('duplicate UUID accepted'); } catch (RuntimeException $e) {}
for ($i=0;$i<50;$i++) pollLog($root.'/logs','staged',128);
$logs=scandir($root.'/logs');
check(count($logs)===7);
foreach ($logs as $f) if ($f!=='.' && $f!=='..') check(filesize($root.'/logs/'.$f)<=128);
try { pollLog($root.'/logs','secret /path'); throw new LogicException('arbitrary log accepted'); } catch (RuntimeException $e) {}
echo "fixture ok\n";
