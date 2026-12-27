<?php
declare(strict_types=1);

const REQUEST_REPOSITORY = 'nixlovemi/pg-body-tracker';
const REQUEST_ENVIRONMENT = 'production';
const MAX_REQUEST_BYTES = 8192;
const MAX_SIGNATURE_BYTES = 1024;
const REQUEST_MAX_AGE = 3600;

function exactKeys(array $value, array $keys): bool {
    $actual = array_keys($value);
    sort($actual, SORT_STRING);
    sort($keys, SORT_STRING);
    return $actual === $keys;
}

function validTag(mixed $tag): bool {
    return is_string($tag) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D', $tag) === 1
        && !str_contains($tag, '..') && !str_ends_with($tag, '.lock');
}

function validRequestId(mixed $id): bool {
    return is_string($id) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',$id) === 1;
}

function authenticatedRequest(string $raw, string $signature, string $publicKey, int $now): array {
    if (strlen($raw) > MAX_REQUEST_BYTES || strlen($signature) > MAX_SIGNATURE_BYTES || strlen($publicKey) > 8192) bad();
    // PEM public key only; private key material must never be on the server.
    if (!str_starts_with($publicKey, '-----BEGIN PUBLIC KEY-----')) bad();
    $key = openssl_pkey_get_public($publicKey);
    if ($key === false) bad();
    $details = openssl_pkey_get_details($key);
    if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 3072 || $details['bits'] > 8192
        || strlen($signature) !== intdiv($details['bits'] + 7, 8)
        || openssl_verify($raw, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) bad();

    // Only interpret authenticated bytes. Exact canonical serialization also rejects duplicate keys.
    $r = json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($r) || !exactKeys($r,['schema','repository','environment','request_id','sequence','tag','commit',
        'manifest_sha256','issued_at','expires_at','approved'])) bad();
    ksort($r,SORT_STRING);
    if ($raw !== json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n") bad();
    if ($r['schema'] !== 1 || $r['repository'] !== REQUEST_REPOSITORY || $r['environment'] !== REQUEST_ENVIRONMENT
        || $r['approved'] !== true || !validRequestId($r['request_id']) || !validTag($r['tag'])
        || !isSha($r['commit'],40) || !isSha($r['manifest_sha256'])
        || !is_int($r['sequence']) || $r['sequence'] < 1 || $r['sequence'] > 2147483647
        || !is_int($r['issued_at']) || !is_int($r['expires_at'])
        || $r['issued_at'] < $now - REQUEST_MAX_AGE || $r['issued_at'] > $now + 60
        || $r['expires_at'] <= $now || $r['expires_at'] <= $r['issued_at']
        || $r['expires_at'] - $r['issued_at'] > REQUEST_MAX_AGE) bad();
    return $r;
}

function boundedRegular(string $path, int $max, bool $private = true): string {
    $st = @lstat($path);
    if ($st === false || ($st['mode'] & 0170000) !== 0100000 || $st['nlink'] !== 1
        || $st['size'] < 1 || $st['size'] > $max || ($private && ($st['mode'] & 0077) !== 0)) bad();
    $raw = file_get_contents($path);
    if ($raw === false || strlen($raw) !== $st['size']) bad();
    return $raw;
}

function readLedger(string $path): array {
    $v = json_decode(boundedRegular($path,4096),true,16,JSON_THROW_ON_ERROR);
    if (!is_array($v) || !exactKeys($v,['schema','highest_sequence','request_id','status','manifest_sha256','commit'])
        || $v['schema'] !== 1 || !is_int($v['highest_sequence']) || $v['highest_sequence'] < 0 || $v['highest_sequence'] > 2147483647
        || !in_array($v['status'],['idle','preparing','prepared','prepared_local','rejected','resolved'],true)) bad();
    if ($v['highest_sequence'] === 0) {
        if ($v['status'] !== 'idle' || $v['request_id'] !== null || $v['manifest_sha256'] !== null || $v['commit'] !== null) bad();
    } elseif (!validRequestId($v['request_id']) || !isSha($v['manifest_sha256']) || !isSha($v['commit'],40) || $v['status'] === 'idle') bad();
    return $v;
}

function assertNextRequest(array $ledger,array $r): void {
    if (!in_array($ledger['status'],['idle','resolved'],true)
        || $r['sequence'] !== $ledger['highest_sequence']+1 || $r['request_id'] === $ledger['request_id']) bad();
}

// Same-directory exclusive temporary file, atomic visibility and fsync when available.
// Caller must hold the permanent publication lock; no other process may write ledger.
function persistLedger(string $path,array $r,string $status): void {
    $data = ['schema'=>1,'highest_sequence'=>$r['sequence'],'request_id'=>$r['request_id'],
        'manifest_sha256'=>$r['manifest_sha256'],'commit'=>$r['commit'],'status'=>$status];
    $tmp = dirname($path).'/.ledger-'.bin2hex(random_bytes(16));
    $h = fopen($tmp,'x+b');
    if ($h === false) bad();
    try {
        $raw = json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
        if (!chmod($tmp,0600) || fwrite($h,$raw) !== strlen($raw) || !fflush($h) || (function_exists('fsync') && !fsync($h))) bad();
        fclose($h);
        $h = null;
        if (!rename($tmp,$path)) bad();
    } finally {
        if (is_resource($h)) fclose($h);
        if (is_file($tmp)) unlink($tmp);
    }
}
