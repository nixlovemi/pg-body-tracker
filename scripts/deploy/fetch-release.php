<?php
declare(strict_types=1);

// Anonymous, bounded HTTPS requests only. Never use URLs supplied by a request.
function allowedDownloadUrl(string $url): bool {
    $u = parse_url($url);
    return is_array($u) && ($u['scheme'] ?? '') === 'https'
        && in_array($u['host'] ?? '', ['api.github.com','raw.githubusercontent.com','github.com',
            'release-assets.githubusercontent.com','objects.githubusercontent.com'], true)
        && !isset($u['user'],$u['pass']) && !isset($u['user']) && !isset($u['pass'])
        && !isset($u['fragment']) && (!isset($u['port']) || $u['port'] === 443);
}

function downloadPublic(string $url,string $destination,int $limit): void {
    $out = fopen($destination,'x+b');
    if ($out === false) bad();
    try {
        for ($redirects=0;$redirects<=3;$redirects++) {
            if (!allowedDownloadUrl($url) || !ftruncate($out,0) || !rewind($out)) bad();
            $size=0;
            $ch=curl_init($url);
            if ($ch === false) bad();
            try {
                curl_setopt_array($ch,[
                    CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>300,
                    CURLOPT_LOW_SPEED_LIMIT=>1024,CURLOPT_LOW_SPEED_TIME=>30,
                    CURLOPT_USERAGENT=>'PG-Body-Tracker-deploy-verifier',
                    CURLOPT_MAXFILESIZE=>$limit,
                    CURLOPT_WRITEFUNCTION=>static function ($handle,string $data) use ($out,&$size,$limit): int {
                        $n=strlen($data);
                        if ($size+$n>$limit || fwrite($out,$data)!==$n) return 0;
                        $size+=$n;
                        return $n;
                    },
                ]);
                $ok=curl_exec($ch);
                $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
                $next=curl_getinfo($ch,CURLINFO_REDIRECT_URL);
            } finally {
                curl_close($ch);
            }
            if ($ok!==true) bad();
            if ($status===200 && $size>0 && fflush($out)) return;
            if (!in_array($status,[301,302,303,307,308],true) || !is_string($next) || $next==='') bad();
            $url=$next;
        }
        bad();
    } finally {
        fclose($out);
    }
}

function githubJson(string $apiPath,string $scratch): array {
    $tmp=$scratch.'/.api-'.bin2hex(random_bytes(8));
    try {
        downloadPublic('https://api.github.com/repos/'.REQUEST_REPOSITORY.$apiPath,$tmp,1024*1024);
        $raw=boundedRegular($tmp,1024*1024);
        $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data)) bad();
        return $data;
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}
function resolveRequestRef(string $scratch): string {
    $ref=githubJson('/git/ref/heads/deploy-requests/production',$scratch);
    if (($ref['ref']??null)!=='refs/heads/deploy-requests/production' || ($ref['object']['type']??null)!=='commit'
        || !isSha($ref['object']['sha']??null,40)) bad();
    return $ref['object']['sha'];
}
function resolveTag(string $tag,string $scratch): string {
    if (!validTag($tag)) bad();
    $ref=githubJson('/git/ref/tags/'.rawurlencode($tag),$scratch);
    if (($ref['ref']??null)!=='refs/tags/'.$tag) bad();
    $object=$ref['object']??[];
    for ($i=0;$i<=4;$i++) {
        if (!isSha($object['sha']??null,40)) bad();
        if (($object['type']??null)==='commit') return $object['sha'];
        if (($object['type']??null)!=='tag') bad();
        $data=githubJson('/git/tags/'.$object['sha'],$scratch);
        if (($data['sha']??null)!==$object['sha']) bad();
        $object=$data['object']??[];
    }
    bad();
}
function getReleaseAssets(array $request,string $scratch): array {
    $tag=$request['tag'];
    $data=githubJson('/releases/tags/'.rawurlencode($tag),$scratch);
    if (($data['tag_name']??null)!==$tag || ($data['draft']??null)!==false || ($data['prerelease']??null)!==false
        || !is_array($data['assets']??null)) bad();
    $sizes=[];
    foreach ($data['assets'] as $asset) {
        $name=$asset['name']??null;
        if (!in_array($name,['manifest.json','runtime.tar.gz'],true)) continue;
        if (isset($sizes[$name]) || !is_int($asset['size']??null) || $asset['size']<1
            || ($asset['state']??null)!=='uploaded') bad();
        $sizes[$name]=$asset['size'];
    }
    if (!isset($sizes['manifest.json'],$sizes['runtime.tar.gz']) || $sizes['manifest.json']>MAX_MANIFEST
        || $sizes['runtime.tar.gz']>256*1024**2) bad();
    return $sizes;
}
function releaseUrl(string $tag,string $asset): string {
    if (!validTag($tag) || !in_array($asset,['manifest.json','runtime.tar.gz'],true)) bad();
    return 'https://github.com/'.REQUEST_REPOSITORY.'/releases/download/'.rawurlencode($tag).'/'.$asset;
}
