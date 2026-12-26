<?php
declare(strict_types=1);
// Operator-only proposal: outputs drafts to private stdout. Never writes an
// approval, runs migrations, executes the target, or opens/closes admission.
if (PHP_SAPI!=='cli') exit(64);
umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0');
foreach (['runtime-validation','request-validation','private-release-state','overlay-planning','overlay-transaction',
    'verified-overlay','migration-gate','server-adapter'] as $f) require __DIR__.'/'.$f.'.php';
$lock=null;
try {
    if ($argc!==3) bad();
    [, $app,$private]=$argv;
    if (realpath($app)!==$app || $app==='/' || $private==='/' || under($app,$private) || under($private,$app)) bad();
    $private=privateDir($private); $control=privateDir($private.'/control'); $state=privateDir($private.'/state');
    if (realpath(__DIR__)!==$control) bad();
    $lock=rehearsalLock($state.'/deploy.lock');
    strictPrivateFile($state.'/request-ledger.json'); $ledger=readLedger($state.'/request-ledger.json');
    $policy=jsonFile($control.'/runtime-policy.json');
    $ctx=verifiedOverlay($private,$app,$ledger,$policy,true);
    $plan=($ctx['draft_plan'])();
    $target=migrationFiles($ctx['files']);
    [$laravel,$kernel]=bootDeploymentLaravel($app);
    if (!$laravel->environment('production') || $laravel['config']->get('app.debug')!==false) bad();
    $pdo=$laravel['db']->connection()->getPdo();
    $identity=deploymentDbIdentity($pdo);
    $pdo=deploymentConnection($laravel,'production',$identity);
    $observed=mariaMigrationSnapshot($pdo,file_get_contents($control.'/migration-schema-audit.sql'));
    $current=[];
    foreach ($observed['applied'] as $name=>$batch) {
        if (!isset($target[$name])) bad();
        $file=$app.'/database/migrations/'.$name.'.php';
        if (inspect($app,'database/migrations/'.$name.'.php')['kind']!=='file') bad();
        $hash=hash_file('sha256',$file);
        if (!is_string($hash) || !hash_equals($target[$name],$hash)) bad();
        $current[$name]=$hash;
    }
    ksort($current,SORT_STRING);
    $pending=array_keys(array_diff_key($target,$observed['applied'])); sort($pending,SORT_STRING);
    echo json_encode([
        'WARNING'=>'DRAFT ONLY: review schema/data effects, backup restoration, FTP/web drain and quota; not an authorization.',
        'overlay_plan'=>$plan,
        'overlay_approval'=>['schema'=>1,'request_id'=>$ledger['request_id'],'plan_sha256'=>hash('sha256',txJson($plan))],
        'migration_approval'=>['schema'=>1,'request_id'=>$ledger['request_id'],'manifest_sha256'=>$ledger['manifest_sha256'],
            'before'=>$observed,'applied_files'=>$current,'pending'=>$pending,
            'after_schema_sha256'=>$pending?null:$observed['schema_sha256'],'database_backup_sha256'=>null],
        'execution_approval'=>['schema'=>1,'request_id'=>$ledger['request_id'],'manifest_sha256'=>$ledger['manifest_sha256'],
            'db_identity_sha256'=>$identity,'ftp_backup_sha256'=>null,'db_backup_sha256'=>null,
            'drain_seconds'=>null,'web_ftp_quiesced'=>false,'max_private_kib'=>null],
    ],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $ignored) {
    fwrite(STDERR,"Approval proposal rejected; inspect private state.\n"); exit(1);
} finally { if (is_resource($lock)) fclose($lock); }
