<?php
declare(strict_types=1);
// Private CLI candidate, invoked only by execute-release.sh with inherited locks.
// No fixture mode, no direct HTTP entrypoint, no proc_open or arbitrary commands.
if (PHP_SAPI!=='cli') exit(64);
umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0');
foreach (['runtime-validation','request-validation','private-release-state','overlay-planning','overlay-transaction',
    'verified-overlay','migration-gate','lifecycle','laravel-lifecycle','server-adapter','retention','retention-history'] as $f) require __DIR__.'/'.$f.'.php';

function serverJson(string $path,int $limit=MAX_MANIFEST): array {
    strictPrivateFile($path);
    $v=json_decode(boundedRegular($path,$limit),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($v)) bad();
    return $v;
}
function inheritedLock(int $fd,string $path) {
    $s=strictPrivateFile($path);
    $h=fopen('php://fd/'.$fd,'rb');
    if ($h===false) bad();
    $opened=fstat($h);
    if ($opened===false || $opened['ino']!==$s['ino'] || $opened['dev']!==$s['dev'] || !flock($h,LOCK_EX|LOCK_NB)) bad();
    return $h;
}
function serverMarker(string $path,string $value,bool $create): void {
    if (txStat($path)===false) {
        if (!$create) bad();
        txWrite($path,$value);
    }
    strictPrivateFile($path);
    if (boundedRegular($path,128)!==$value) bad();
}
function serverUnmark(string $path,string $value): void {
    serverMarker($path,$value,false);
    if (!unlink($path)) bad();
}
function closeServerAdmission(string $pause,string $web): void {
    serverMarker($pause,"deployment-paused\n",true);
    serverMarker($web,"deployment-maintenance\n",true);
}
function confirmServerClosed(string $pause,string $web): void {
    serverMarker($pause,"deployment-paused\n",false);
    serverMarker($web,"deployment-maintenance\n",false);
}
function serverApproval(string $control,array $ledger): array {
    $a=serverJson($control.'/execution-approval.json',4096);
    if (!exactKeys($a,['schema','request_id','manifest_sha256','db_identity_sha256','ftp_backup_sha256','db_backup_sha256',
            'drain_seconds','web_ftp_quiesced','max_private_kib']) || $a['schema']!==1
        || $a['request_id']!==$ledger['request_id'] || $a['manifest_sha256']!==$ledger['manifest_sha256']
        || !isSha($a['db_identity_sha256']) || !isSha($a['ftp_backup_sha256']) || !isSha($a['db_backup_sha256'])
        || !is_int($a['drain_seconds']) || $a['drain_seconds']<5 || $a['drain_seconds']>600
        || $a['web_ftp_quiesced']!==true || !is_int($a['max_private_kib']) || $a['max_private_kib']<1 || $a['max_private_kib']>4194304) bad();
    return $a;
}
function serverPhase(?array $v,array $ledger,string $expected): bool {
    $phases=['closing_admission','prechecking','overlay_applying','overlay_applied','migration_started','migration_verified',
        'config_cleared','route_cleared','view_cleared','checking_internal_health','opening_web','resuming_scheduler',
        'succeeded','failed_before_migration','failed_after_migration'];
    if (!in_array($expected,$phases,true) || $v===null || ($v['schema']??null)!==1 || ($v['request_id']??null)!==$ledger['request_id']
        || ($v['commit']??null)!==$ledger['commit'] || ($v['manifest_sha256']??null)!==$ledger['manifest_sha256']
        || ($v['phase']??null)!==$expected || !is_bool($v['database_boundary_crossed']??null)
        || !is_bool($v['admission_confirmed_closed']??null)
        || (in_array($expected,['closing_admission','prechecking','overlay_applying','overlay_applied','failed_before_migration'],true) && $v['database_boundary_crossed'])
        || (in_array($expected,['migration_started','failed_after_migration'],true) && !$v['database_boundary_crossed'])) bad();
    return $v['database_boundary_crossed'];
}
function serverReadStage(string $private,array $ledger,array $policy): array {
    $root=privateDir(privateDir($private.'/staging').'/verified-'.$ledger['request_id']);
    $path=$root.'/manifest.json'; strictPrivateFile($path);
    $m=jsonFile($path,$ledger['manifest_sha256']);
    if ($m['commit']!==$ledger['commit'] || !validTag($m['tag']) || str_starts_with($m['tag'],'fixture-')) bad();
    return [$root,$m,manifestFiles($m,$policy)];
}
function checkServerRuntime(string $app,array $files): void {
    foreach ($files as $name=>$f) if (!txSame(inspect($app,$name),txAfter($f))) bad();
}
function cleanupReceived(string $private,string $prepared,array $manifest): void {
    $dir=privateDir($private.'/staging/incoming');
    $names=array_values(array_diff(scandir($dir),['.','..'])); sort($names,SORT_STRING);
    if ($names!==['manifest.json','request.json','request.sig','runtime.tar.gz']) bad();
    foreach (['manifest.json','request.json','request.sig'] as $name) {
        strictPrivateFile($dir.'/'.$name); strictPrivateFile($prepared.'/'.$name);
        if (hash_file('sha256',$dir.'/'.$name)!==hash_file('sha256',$prepared.'/'.$name)) bad();
    }
    $s=strictPrivateFile($dir.'/runtime.tar.gz');
    if ($s['size']!==$manifest['archive']['size'] || !hash_equals($manifest['archive']['sha256'],hash_file('sha256',$dir.'/runtime.tar.gz'))) bad();
    foreach ($names as $name) if (!unlink($dir.'/'.$name)) bad();
    if (!rmdir($dir)) bad();
}
$locks=[];
try {
    if ($argc!==4) bad();
    [$script,$action,$app,$private]=$argv;
    $allowed=['begin','close','precheck','overlay','migrate','config-clear','route-clear','view-clear','internal','open','external','finish','fail','watchdog','status','retention'];
    if (!in_array($action,$allowed,true) || realpath($app)!==$app || $app==='/' || $private=== '/' || under($app,$private) || under($private,$app)) bad();
    $private=privateDir($private); $control=privateDir($private.'/control'); $state=privateDir($private.'/state');
    if (realpath(__DIR__)!==$control) bad();
    $locks[]=inheritedLock(8,$state.'/deploy.lock');
    if (!in_array($action,['status','retention'],true)) $locks[]=inheritedLock(9,$state.'/application.lock');
    $ledgerPath=$state.'/request-ledger.json'; strictPrivateFile($ledgerPath); $ledger=readLedger($ledgerPath);
    if ($action==='retention') {
        serverMarker($control.'/retention.enabled',"restored-archive-only-v1\n",false);
        $now=time();
        $history=releaseRetentionHistory($state,$ledger,$now);
        $count=pruneRetired($private,$history,$ledger['request_id'],$now);
        echo "Retention completed: ".$count." entries removed.\n";
        exit(0);
    }
    if ($ledger['status']==='idle' && $action==='status') {
        echo txJson(['schema'=>1,'ready'=>false,'phase'=>'idle','request_id'=>null,'tag'=>null,'commit'=>null]); exit(0);
    }
    if (!in_array($ledger['status'],['prepared','resolved'],true)) bad();
    $path=$state.'/lifecycle-'.$ledger['request_id'].'.json';
    $contextPath=$state.'/execution-'.$ledger['request_id'].'.json';
    $life=txStat($path)===false?null:serverJson($path,4096);
    $pause=$state.'/application.pause'; $web=$app.'/.pgbt-maintenance';
    if ($action==='status') {
        $ready=$ledger['status']==='resolved' && ($life['phase']??null)==='succeeded'
            && is_bool(serverPhase($life,$ledger,'succeeded'))
            && validTag($life['published_tag']??null) && txStat($web)===false && txStat($pause)===false;
        if ($ready) {
            $receipt=serverJson($state.'/current-release.json',4096);
            $ready=$receipt===['schema'=>1,'request_id'=>$ledger['request_id'],'commit'=>$ledger['commit'],
                'manifest_sha256'=>$ledger['manifest_sha256'],'tag'=>$life['published_tag']]
                && hash_file('sha256',$control.'/previous-manifest.json')===$ledger['manifest_sha256'];
            if ($ready) {
                $prior=jsonFile($control.'/previous-manifest.json',$ledger['manifest_sha256']);
                checkServerRuntime($app,manifestFiles($prior,jsonFile($control.'/runtime-policy.json')));
            }
        }
        echo txJson(['schema'=>1,'ready'=>$ready,'phase'=>$life['phase']??'prepared',
            'request_id'=>$ledger['request_id'],'tag'=>$ready?$life['published_tag']:null,'commit'=>$ready?$ledger['commit']:null]);
        exit(0);
    }
    if (in_array($action,['fail','watchdog'],true)) {
        if ($life===null || $ledger['status']==='resolved') exit(0);
        // Never reopen or retry; no approval freshness dependency for closing.
        $boundary=serverPhase($life,$ledger,$life['phase']);
        $closed=false;
        try { closeServerAdmission($pause,$web); confirmServerClosed($pause,$web); $closed=true; } catch (Throwable $ignored) {}
        lifecycleRecord($path,$ledger,$boundary?'failed_after_migration':'failed_before_migration',$boundary,$closed);
        if (!$closed) bad();
        exit(0);
    }
    if ($ledger['status']!=='prepared') bad();
    serverMarker($control.'/execute.enabled',"supervised-release-v1\n",false);
    $device=txRootId($app)['dev']; txDir($app,$device);
    // Require the accepted Apache rules, byte-for-byte, before opening a gate.
    foreach (['.htaccess'=>'legacy-root.htaccess','public/.htaccess'=>'legacy-public.htaccess'] as $actual=>$candidate)
        if (inspect($app,$actual)['kind']!=='file' || !hash_equals(hash_file('sha256',$control.'/'.$candidate),hash_file('sha256',$app.'/'.$actual))) bad();
    $policy=jsonFile($control.'/runtime-policy.json');
    $approval=serverApproval($control,$ledger);
    $migrationApproval=serverJson($control.'/migration-approval.json');
    if (($migrationApproval['database_backup_sha256']??null)!==$approval['db_backup_sha256']) bad();
    $frozen=['schema'=>1,'approval_sha256'=>hash_file('sha256',$control.'/execution-approval.json'),
        'migration_sha256'=>hash_file('sha256',$control.'/migration-approval.json'),'app_identity'=>txRootId($app)];
    foreach (['overlay-approval.json','bootstrap-review.json','previous-manifest.json'] as $name) {
        $file=$control.'/'.$name;
        if (txStat($file)===false) $frozen[$name]=null;
        else { strictPrivateFile($file); $frozen[$name]=hash_file('sha256',$file); if (!isSha($frozen[$name])) bad(); }
    }
    if ($action==='begin') {
        privateDir($state.'/history'); privateDir($state.'/restore-attestations');
        if ($life!==null || txStat($contextPath)!==false || txStat($pause)!==false || txStat($web)!==false) bad();
        $ctx=verifiedOverlay($private,$app,$ledger,$policy,true);
        [$plan,]=approvedOverlayPlan($private,$app,$ctx,$policy,$device,$approval['max_private_kib']);
        if ($plan['first_bootstrap'] && $plan['bootstrap_backup_sha256']!==$approval['ftp_backup_sha256']) bad();
        txWrite($contextPath,txJson($frozen));
        lifecycleRecord($path,$ledger,'closing_admission',false,false);
        exit(0);
    }
    if (serverJson($contextPath,4096)!==$frozen) bad();
    [$prepared,$manifest,$files]=serverReadStage($private,$ledger,$policy);
    $target=migrationFiles($files);
    $snapshot=static fn($pdo)=>mariaMigrationSnapshot($pdo,file_get_contents($control.'/migration-schema-audit.sql'));
    $connect=static function() use ($app,$approval): array {
        [$laravel,$kernel]=bootDeploymentLaravel($app);
        return [$laravel,$kernel,deploymentConnection($laravel,'production',$approval['db_identity_sha256'])];
    };
    $expectedAfter=static function() use ($migrationApproval,$ledger,$target): array {
        return verifyMigrationApproval($migrationApproval,$ledger,$target,$migrationApproval['before'])['after'];
    };
    if ($action==='close') {
        serverPhase($life,$ledger,'closing_admission');
        closeServerAdmission($pause,$web); confirmServerClosed($pause,$web);
        deploymentHttp('/',503,2*1024**2);
        sleep($approval['drain_seconds']);
        deploymentHttp('/',503,2*1024**2);
        lifecycleRecord($path,$ledger,'prechecking',false,true);
    } elseif ($action==='precheck') {
        serverPhase($life,$ledger,'prechecking'); confirmServerClosed($pause,$web);
        [,,$pdo]=$connect();
        verifyMigrationApproval($migrationApproval,$ledger,$target,$snapshot($pdo));
        lifecycleRecord($path,$ledger,'overlay_applying',false,true);
    } elseif ($action==='overlay') {
        serverPhase($life,$ledger,'overlay_applying'); confirmServerClosed($pause,$web);
        $ctx=verifiedOverlay($private,$app,$ledger,$policy,true);
        [$plan,$replan]=approvedOverlayPlan($private,$app,$ctx,$policy,$device,$approval['max_private_kib']);
        if ($plan['first_bootstrap'] && $plan['bootstrap_backup_sha256']!==$approval['ftp_backup_sha256']) bad();
        txApply(privateDir($private.'/backups').'/overlay-'.$ledger['request_id'],$app,$ctx['stage'],$ctx['files'],$plan,$policy,$replan,$device,null);
        lifecycleRecord($path,$ledger,'overlay_applied',false,true);
    } elseif ($action==='migrate') {
        serverPhase($life,$ledger,'overlay_applied'); confirmServerClosed($pause,$web);
        checkServerRuntime($app,$files);
        [$laravel,$kernel,$pdo]=$connect();
        deploymentAssertMigrationFiles($laravel,$target);
        $plan=verifyMigrationApproval($migrationApproval,$ledger,$target,$snapshot($pdo));
        $boundary=(bool)$plan['pending'];
        if ($boundary) {
            lifecycleRecord($path,$ledger,'migration_started',true,true);
            lifecycleArtisan('migrate',static fn($n,$a)=>$kernel->call($n,$a));
        }
        if ($snapshot($pdo)!==$plan['after']) bad();
        lifecycleRecord($path,$ledger,'migration_verified',$boundary,true);
    } elseif (in_array($action,['config-clear','route-clear','view-clear'],true)) {
        $previous=['config-clear'=>'migration_verified','route-clear'=>'config_cleared','view-clear'=>'route_cleared'][$action];
        $next=['config-clear'=>'config_cleared','route-clear'=>'route_cleared','view-clear'=>'view_cleared'][$action];
        $boundary=serverPhase($life,$ledger,$previous); confirmServerClosed($pause,$web);
        [,$kernel,$pdo]=$connect();
        if ($snapshot($pdo)!==$expectedAfter()) bad();
        lifecycleArtisan($action,static fn($n,$a)=>$kernel->call($n,$a));
        lifecycleRecord($path,$ledger,$next,$boundary,true);
    } elseif ($action==='internal') {
        $boundary=serverPhase($life,$ledger,'view_cleared'); confirmServerClosed($pause,$web);
        checkServerRuntime($app,$files);
        [$laravel,,$pdo]=$connect();
        if ($snapshot($pdo)!==$expectedAfter()) bad();
        deploymentInternalHealth($laravel);
        lifecycleRecord($path,$ledger,'checking_internal_health',$boundary,true);
    } elseif ($action==='open') {
        $boundary=serverPhase($life,$ledger,'checking_internal_health'); confirmServerClosed($pause,$web);
        lifecycleRecord($path,$ledger,'opening_web',$boundary,false);
        serverUnmark($web,"deployment-maintenance\n");
    } elseif ($action==='external') {
        $boundary=serverPhase($life,$ledger,'opening_web');
        serverMarker($pause,"deployment-paused\n",false);
        if (txStat($web)!==false) bad();
        deploymentExternalHealth($files);
        lifecycleRecord($path,$ledger,'resuming_scheduler',$boundary,false);
    } elseif ($action==='finish') {
        $boundary=serverPhase($life,$ledger,'resuming_scheduler');
        serverMarker($pause,"deployment-paused\n",false);
        if (txStat($web)!==false) bad();
        // No receipt claims success until all health checks have passed.
        cleanupReceived($private,$prepared,$manifest);
        $prior=$control.'/previous-manifest.json';
        txWrite($prior,boundedRegular($prepared.'/manifest.json',MAX_MANIFEST),txStat($prior)!==false);
        $receipt=$state.'/current-release.json';
        txWrite($receipt,txJson(['schema'=>1,'request_id'=>$ledger['request_id'],'commit'=>$ledger['commit'],
            'manifest_sha256'=>$ledger['manifest_sha256'],'tag'=>$manifest['tag']]),txStat($receipt)!==false);
        serverUnmark($pause,"deployment-paused\n");
        lifecycleRecord($path,$ledger,'succeeded',$boundary,false,$manifest['tag']);
        recordReleaseSuccess($state,$ledger,time());
        persistLedger($ledgerPath,['sequence'=>$ledger['highest_sequence'],'request_id'=>$ledger['request_id'],
            'manifest_sha256'=>$ledger['manifest_sha256'],'commit'=>$ledger['commit']],'resolved');
    }
} catch (Throwable $error) {
    fwrite(STDERR,"Deployment step rejected; review private state.\n"); exit(1);
} finally {
    foreach ($locks as $lock) if (is_resource($lock)) fclose($lock);
}
