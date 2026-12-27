<?php
declare(strict_types=1);

// These functions are control-side, not a public endpoint. All connection data
// remains in Laravel config; only a private fingerprint is persisted.
function deploymentDbIdentity(PDO $pdo): string {
    $r=$pdo->query('SELECT DATABASE() AS db, @@hostname AS host, @@port AS port')->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r) || !is_string($r['db']??null) || $r['db']==='' || !is_string($r['host']??null)
        || $r['host']==='' || !preg_match('/\A[0-9]+\z/D',(string)($r['port']??''))) bad();
    return hash('sha256',json_encode([$r['db'],$r['host'],(string)$r['port']],JSON_THROW_ON_ERROR));
}
function deploymentConnection($app,string $environment,string $expectedIdentity): PDO {
    if (!$app->environment($environment) || ($environment==='production' && $app['config']->get('app.debug')!==false)) bad();
    $connection=$app['db']->connection();
    if ($connection->getDriverName()!=='mysql' || $connection->getTablePrefix()!=='') bad();
    $pdo=$connection->getPdo();
    if (!isSha($expectedIdentity) || !hash_equals($expectedIdentity,deploymentDbIdentity($pdo))) bad();
    return $pdo;
}
function bootDeploymentLaravel(string $root) {
    // Fresh process per command. Never print bootstrap output or exception text.
    foreach (['vendor/autoload.php','bootstrap/app.php'] as $path)
        if (inspect($root,$path)['kind']!=='file') bad();
    if (!chdir($root)) bad();
    require $root.'/vendor/autoload.php';
    $app=require $root.'/bootstrap/app.php';
    $kernel=$app->make(\Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    return [$app,$kernel];
}
// Refuse any migration dynamically registered outside the reviewed runtime tree.
function deploymentAssertMigrationFiles($app,array $target): void {
    $migrator=$app->make('migrator');
    $root=realpath($app->databasePath().'/migrations');
    if ($root===false) bad();
    $paths=array_merge($migrator->paths(),[$root]);
    foreach ($paths as $path) if (realpath($path)!==$root) bad();
    $actual=[];
    foreach ($migrator->getMigrationFiles($paths) as $name=>$path) {
        if (!migrationName($name) || realpath($path)!==$root.'/'.$name.'.php' || is_link($path)) bad();
        $actual[$name]=hash_file('sha256',$path);
    }
    ksort($actual,SORT_STRING);
    if ($actual!==$target) bad();
}
function deploymentInternalHealth($app): void {
    foreach (['site.home','app.login'] as $name)
        if (!$app['router']->getRoutes()->getByName($name)) bad();
    foreach (['site.home','layout.partials.google-analytics'] as $view)
        if (!$app['view']->exists($view)) bad();
    if ((int)$app['db']->connection()->selectOne('SELECT 1 AS ok')->ok!==1) bad();
}
// Only fixed HTTPS origin, GET, no redirects or token, bounded body + time.
// Used for web maintenance proof and post-deploy smoke.
function deploymentHttp(string $path,int $expected,int $max): array {
    if (!in_array($path,['/','/js/app.js','/css/app.css'],true) || $max<1 || $max>16*1024**2) bad();
    $ch=curl_init('https://pgbodytracker.com.br'.$path);
    if ($ch===false) bad();
    $body=''; $hash=hash_init('sha256'); $size=0;
    try {
        curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45,
            CURLOPT_USERAGENT=>'PG-Body-Tracker-deploy-health',CURLOPT_HTTPHEADER=>['Cache-Control: no-cache','Accept-Encoding: identity'],
            CURLOPT_WRITEFUNCTION=>static function($h,string $data) use (&$body,&$size,$hash,$max,$path): int {
                $n=strlen($data); $size+=$n;
                if ($size>$max) return 0;
                hash_update($hash,$data);
                if ($path==='/') $body.=$data;
                return $n;
            }]);
        if (curl_exec($ch)!==true || curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==$expected || $size===0) bad();
        $type=curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
        return ['sha256'=>hash_final($hash),'type'=>is_string($type)?strtolower($type):'','body'=>$body];
    } finally { curl_close($ch); }
}
function deploymentExternalHealth(array $files): void {
    $home=deploymentHttp('/',200,2*1024**2);
    if (!str_starts_with($home['type'],'text/html') || stripos($home['body'],'<html')===false) bad();
    foreach (['/js/app.js','/css/app.css'] as $path) {
        $f=$files['public'.$path]??null;
        if (!is_array($f) || !hash_equals($f['sha256'],deploymentHttp($path,200,16*1024**2)['sha256'])) bad();
    }
}
