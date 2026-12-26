<?php
declare(strict_types=1);
// Private shared validation rules; never execute downloaded PHP.
const MAX_MANIFEST = 24 * 1024 * 1024;
const MAX_FILES = 60000;
const MAX_SCAN = 100000;

function bad(): never { throw new RuntimeException('invalid or unsafe deployment input'); }
function under(string $path, string $prefix): bool {
    return $path === $prefix || str_starts_with($path, $prefix . '/');
}
function safePath(string $p): bool {
    return preg_match('/\A[A-Za-z0-9_.\/+@ -]+\z/D', $p) === 1
        && !str_starts_with($p, '/') && !array_intersect(explode('/', $p), ['', '.', '..']);
}
function protectedPath(string $p, array $policy): bool {
    if (in_array($p, $policy['protected_files'], true)) return true;
    foreach ($policy['protected_prefixes'] as $prefix) if (under($p, $prefix)) return true;
    foreach (explode('/', $p) as $part)
        if (str_starts_with($part, '.env') || in_array($part, ['.git','.htaccess','.htpasswd'], true)) return true;
    return false;
}
function managedPath(string $p, array $policy): bool {
    if (!safePath($p) || protectedPath($p, $policy)) return false;
    if (under($p, 'vendor')) return true;
    if (preg_match('~'.$policy['cron_entrypoint_pattern'].'~D', $p) === 1) return true;
    if (in_array($p, $policy['source_files'], true) ||
        in_array($p, $policy['build_required'], true) ||
        in_array($p, $policy['build_optional'], true)) return true;
    foreach (explode('/', $p) as $part) if (str_starts_with($part, '.')) return false;
    foreach ($policy['source_prefixes'] as $prefix) if (under($p, $prefix)) return true;
    return false;
}
function jsonFile(string $p, ?string $expectedHash = null): array {
    if (!is_file($p) || is_link($p) || filesize($p) > MAX_MANIFEST) bad();
    $raw = file_get_contents($p);
    if ($raw === false || strlen($raw) > MAX_MANIFEST) bad();
    if ($expectedHash !== null && !hash_equals($expectedHash, hash('sha256', $raw))) bad();
    $v = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($v)) bad();
    return $v;
}
function isSha(mixed $s, int $len = 64): bool {
    return is_string($s) && preg_match('/\A[a-f0-9]{'.$len.'}\z/D', $s) === 1;
}
function manifestFiles(array $m, array $policy): array {
    if (($m['schema'] ?? null) !== 1 || !isSha($m['commit'] ?? null, 40)
        || !is_string($m['tag'] ?? null) || !is_array($m['files'] ?? null)
        || !array_is_list($m['files']) || count($m['files']) > MAX_FILES
        || !isSha($m['composer_lock_sha256'] ?? null) || !isSha($m['npm_lock_sha256'] ?? null)) bad();
    $files = []; $size = 0;
    foreach ($m['files'] as $f) {
        if (!is_array($f) || count($f) !== 4 || !is_string($f['path'] ?? null)
            || !managedPath($f['path'], $policy) || isset($files[$f['path']])
            || !is_int($f['size'] ?? null) || $f['size'] < 0 || $f['size'] > 128*1024**2
            || !isSha($f['sha256'] ?? null) || !in_array($f['mode'] ?? null, ['0644','0755'], true)) bad();
        $files[$f['path']] = $f;
        $size += $f['size'];
        if ($size > 1024**3) bad();
    }
    $a = $m['archive'] ?? [];
    if (($a['name'] ?? null) !== 'runtime.tar.gz' || ($a['expanded_size'] ?? null) !== $size
        || !is_int($a['size'] ?? null) || $a['size'] <= 0 || $a['size'] > 256*1024**2
        || !isSha($a['sha256'] ?? null)) bad();
    foreach (array_merge($policy['required_runtime'], $policy['source_files'], $policy['build_required']) as $p)
        if (!isset($files[$p])) bad();
    ksort($files, SORT_STRING);
    return $files;
}
