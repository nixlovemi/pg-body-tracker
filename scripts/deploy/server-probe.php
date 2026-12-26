<?php
declare(strict_types=1);
// Private, CLI-only observational probe; Laravel bootstrap may warm caches.
// No DDL, no application data or credentials in output.
if (PHP_SAPI!=='cli') exit(64);
umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0');
foreach (['runtime-validation','request-validation','private-release-state','overlay-planning','migration-gate','server-adapter'] as $name) require __DIR__.'/'.$name.'.php';
try {
    if ($argc!==2 || realpath($argv[1])!==$argv[1] || $argv[1]==='/' || under(__DIR__,$argv[1])) bad();
    privateDir(__DIR__);
    ob_start();
    [$app,$kernel]=bootDeploymentLaravel($argv[1]);
    $pdo=$app['db']->connection()->getPdo();
    $identity=deploymentDbIdentity($pdo);
    $pdo=deploymentConnection($app,'production',$identity);
    $snapshot=mariaMigrationSnapshot($pdo,file_get_contents(__DIR__.'/migration-schema-audit.sql'));
    ob_end_clean();
    echo json_encode(['schema'=>1,'database_identity_sha256'=>$identity,'snapshot'=>$snapshot],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
} catch (Throwable $e) {
    if (ob_get_level()) ob_end_clean();
    fwrite(STDERR,"Private deployment probe rejected.\n"); exit(1);
}
