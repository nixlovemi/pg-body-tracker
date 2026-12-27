<?php
declare(strict_types=1);

function exactGz($gz,int $n): string {
    $data = '';
    while (strlen($data) < $n) {
        $chunk = gzread($gz,$n-strlen($data));
        if ($chunk === false || $chunk === '') bad();
        $data .= $chunk;
    }
    return $data;
}
function tarNumber(string $field): int {
    if (!preg_match('/\A[0-7]+[\x00 ]+\z/D',$field)) bad();
    return (int) octdec(rtrim($field,"\0 "));
}
function tarString(string $field): string {
    return rtrim($field,"\0");
}
function safeStageParents(string $root,string $path): string {
    $parts = explode('/',$path);
    $leaf = array_pop($parts);
    $dir = $root;
    foreach ($parts as $part) {
        $dir .= '/'.$part;
        $st = @lstat($dir);
        if ($st === false) {
            if (!mkdir($dir,0700)) bad();
        } elseif (($st['mode'] & 0170000) !== 0040000 || ($st['mode'] & 0077) !== 0) bad();
    }
    return $dir.'/'.$leaf;
}

// Extract only exact regular USTAR members in manifest order. No tar/Phar subprocess,
// links, special files, directory headers, PAX/GNU extensions, or permissions from archive.
function extractVerifiedArchive(string $archive,string $destination,array $files): void {
    if (!mkdir($destination,0700)) bad();
    $gz = gzopen($archive,'rb');
    if ($gz === false) bad();
    try {
        foreach ($files as $path=>$f) {
            $header = exactGz($gz,512);
            $checksum = tarNumber(substr($header,148,8));
            $forChecksum = substr_replace($header,str_repeat(' ',8),148,8);
            if ($checksum !== array_sum(unpack('C*',$forChecksum))
                || substr($header,257,8) !== ("ustar\0"."00")
                || substr($header,156,1) !== '0' || trim(substr($header,157,100),"\0") !== ''
                || tarNumber(substr($header,124,12)) !== $f['size']
                || tarNumber(substr($header,100,8)) !== octdec($f['mode'])) bad();
            $name = tarString(substr($header,0,100));
            $prefix = tarString(substr($header,345,155));
            if (($prefix === '' ? $name : $prefix.'/'.$name) !== $path) bad();
            $to = safeStageParents($destination,$path);
            $out = fopen($to,'x+b'); // never replace, even on duplicate entries
            if ($out === false) bad();
            $hash = hash_init('sha256');
            try {
                $remaining = $f['size'];
                while ($remaining > 0) {
                    $chunk = exactGz($gz,min(65536,$remaining));
                    hash_update($hash,$chunk);
                    if (fwrite($out,$chunk) !== strlen($chunk)) bad();
                    $remaining -= strlen($chunk);
                }
                if (!hash_equals($f['sha256'],hash_final($hash)) || !fflush($out)
                    || !chmod($to,octdec($f['mode']) & 0700)) bad();
            } finally {
                fclose($out);
            }
            $pad = (512 - $f['size'] % 512) % 512;
            if ($pad && exactGz($gz,$pad) !== str_repeat("\0",$pad)) bad();
        }
        if (exactGz($gz,1024) !== str_repeat("\0",1024)) bad();
        // Python USTAR pads to a record boundary. Bound remaining decompression.
        $trailing = 0;
        while (!gzeof($gz)) {
            $chunk = gzread($gz,1024);
            if ($chunk === false || trim($chunk,"\0") !== '') bad();
            $trailing += strlen($chunk);
            if ($trailing > 10240 || ($chunk === '' && !gzeof($gz))) bad();
        }
    } finally {
        gzclose($gz);
    }
}
