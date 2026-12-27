<?php
declare(strict_types=1);

// Trusted control code, outside the runtime package. No database writes here.
function migrationName(mixed $name): bool {
    return is_string($name) && preg_match('/\A[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+\z/D',$name)===1;
}
function migrationFiles(array $files): array {
    $out=[];
    foreach ($files as $path=>$file) {
        if (!str_starts_with($path,'database/migrations/')) continue;
        $name=substr($path,strlen('database/migrations/'),-4);
        if (!str_ends_with($path,'.php') || !migrationName($name) || isset($out[$name])
            || !isSha($file['sha256']??null)) bad();
        $out[$name]=$file['sha256'];
    }
    if (!$out) bad();
    ksort($out,SORT_STRING);
    return $out;
}
function migrationSnapshot(array $snapshot): array {
    if (!exactKeys($snapshot,['schema_sha256','applied']) || !isSha($snapshot['schema_sha256'])
        || !is_array($snapshot['applied']) || !$snapshot['applied'] || count($snapshot['applied'])>10000) bad();
    $applied=$snapshot['applied'];
    foreach ($applied as $name=>$batch)
        if (!migrationName($name) || !is_int($batch) || $batch<1 || $batch>=2147483647) bad();
    ksort($applied,SORT_STRING);
    return ['schema_sha256'=>$snapshot['schema_sha256'],'applied'=>$applied];
}
// Uses the fixed, reviewed migration-schema-audit.sql, not SQL from request or release.
// Only metadata and migration ledger, never application data. No output.
function mariaMigrationSnapshot(PDO $pdo,string $auditSql): array {
    $rows=$pdo->query($auditSql);
    if ($rows===false) bad();
    $canonical=[]; $server=false; $tables=[]; $bytes=0;
    while (($value=$rows->fetchColumn())!==false) {
        if (count($canonical)>=100000 || !is_string($value) || strlen($value)>1048576 || ($bytes+=strlen($value))>16*1024**2) bad();
        $row=json_decode($value,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($row) || !is_string($row['kind']??null)) bad();
        if ($row['kind']==='server') {
            if ($server || !preg_match('/\A10\.6\.[0-9]+.*MariaDB/i',$row['version']??'')) bad();
            $server=true;
        }
        if ($row['kind']==='table') $tables[$row['table']]=true;
        ksort($row,SORT_STRING);
        $canonical[]=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
    $rows->closeCursor();
    if (!$server || array_diff(['migrations','users','clients','avaliations'],array_keys($tables))) bad();
    sort($canonical,SORT_STRING);
    if (count($canonical)!==count(array_unique($canonical))) bad();
    $applied=[];
    $rows=$pdo->query('SELECT migration, batch FROM migrations');
    if ($rows===false) bad();
    while (($row=$rows->fetch(PDO::FETCH_ASSOC))!==false) {
        $name=$row['migration']??null; $batch=$row['batch']??null;
        if (!migrationName($name) || isset($applied[$name]) || count($applied)>=10000
            || !preg_match('/\A[1-9][0-9]{0,9}\z/D',(string)$batch)) bad();
        $applied[$name]=(int)$batch;
    }
    $rows->closeCursor();
    return migrationSnapshot(['schema_sha256'=>hash('sha256',implode("\n",$canonical)."\n"),'applied'=>$applied]);
}
// An approval is private, specific to the exact manifest+request, and based on
// a separately reconciled schema, tested backup, and migration rehearsal.
function verifyMigrationApproval(array $approval,array $ledger,array $target,array $observed): array {
    if (!exactKeys($approval,['schema','request_id','manifest_sha256','before','applied_files','pending','after_schema_sha256','database_backup_sha256'])
        || $approval['schema']!==1 || $approval['request_id']!==$ledger['request_id']
        || $approval['manifest_sha256']!==$ledger['manifest_sha256']
        || !isSha($approval['after_schema_sha256']) || !isSha($approval['database_backup_sha256'])
        || !is_array($approval['applied_files']) || !is_array($approval['pending'])
        || !array_is_list($approval['pending'])) bad();
    $before=migrationSnapshot($approval['before']);
    if ($before!==migrationSnapshot($observed)) bad();
    $appliedFiles=$approval['applied_files'];
    ksort($appliedFiles,SORT_STRING);
    if (array_keys($appliedFiles)!==array_keys($before['applied'])) bad();
    foreach ($appliedFiles as $name=>$hash)
        if (!isSha($hash) || !isset($target[$name]) || !hash_equals($hash,$target[$name])) bad();
    $pending=array_keys(array_diff_key($target,$before['applied']));
    sort($pending,SORT_STRING);
    if ($approval['pending']!==$pending) bad();
    $after=$before['applied'];
    if ($pending) {
        $batch=max($after)+1;
        foreach ($pending as $name) $after[$name]=$batch;
    } elseif ($approval['after_schema_sha256']!==$before['schema_sha256']) bad();
    ksort($after,SORT_STRING);
    return ['pending'=>$pending,'after'=>['schema_sha256'=>$approval['after_schema_sha256'],'applied'=>$after]];
}
