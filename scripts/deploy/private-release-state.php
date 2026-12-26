<?php
declare(strict_types=1);
function privateDir(string $path): string {
    $r=realpath($path);
    $s=@lstat($path);
    if ($r===false || $r!==$path || $s===false || ($s['mode']&0170000)!==0040000
        || ($s['mode']&07777)!==0700 || $s['uid']!==posix_geteuid()) bad();
    return $r;
}
function strictPrivateFile(string $path): array {
    $s=@lstat($path);
    if ($s===false || ($s['mode']&0170000)!==0100000 || ($s['mode']&07777)!==0600
        || $s['nlink']!==1 || $s['uid']!==posix_geteuid()) bad();
    return $s;
}
function budget(string $root,int $extra,int $cap): void {
    // Approximate account-local bytes (including allocated blocks); real provider
    // quota must also be verified before activation. Never traverse symlinks.
    $stack=[$root]; $used=0; $count=0;
    while ($stack) {
        $p=array_pop($stack);
        $s=@lstat($p);
        if ($s===false || ++$count>250000) bad();
        $used+=max($s['size'],($s['blocks']??0)*512);
        if ($used+$extra>$cap) bad();
        if (($s['mode']&0170000)===0040000) {
            $entries=scandir($p);
            if ($entries===false) bad();
            foreach ($entries as $name) if ($name!=='.' && $name!=='..') $stack[]=$p.'/'.$name;
        }
    }
    $free=disk_free_space($root);
    if ($free===false || $free<$extra+128*1024**2) bad();
}
function validateManifest(string $raw,array $request,array $policy): array {
    if (!hash_equals($request['manifest_sha256'],hash('sha256',$raw))) bad();
    $m=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($m) || !exactKeys($m,['schema','tag','commit','archive','composer_lock_sha256','npm_lock_sha256','files'])
        || ($m['tag']??null)!==$request['tag'] || ($m['commit']??null)!==$request['commit']
        || !is_array($m['archive']??null) || !exactKeys($m['archive'],['name','size','sha256','expanded_size'])) bad();
    $files=manifestFiles($m,$policy);
    foreach ($files as $path=>$f) {
        $parent=dirname($path);
        while ($parent!=='.') {
            if (isset($files[$parent])) bad();
            $parent=dirname($parent);
        }
    }
    if (!hash_equals($m['composer_lock_sha256'],$files['composer.lock']['sha256'])) bad();
    return [$m,$files];
}

