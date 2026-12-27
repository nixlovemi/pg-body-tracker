<?php

namespace App\Support;

use RuntimeException;

final class DeploymentStatus
{
    private static function reject(): void
    {
        throw new RuntimeException('Deployment status unavailable.');
    }

    private static function directory(string $path): string
    {
        clearstatcache(true,$path);
        $s = @lstat($path);
        if (realpath($path) !== $path || !$s || ($s['mode'] & 0177777) !== 0040700
            || $s['uid'] !== posix_geteuid()) self::reject();
        return $path;
    }

    private static function file(string $path, int $limit): string
    {
        clearstatcache(true,$path);
        $s = @lstat($path);
        if (!$s || ($s['mode'] & 0177777) !== 0100600 || $s['uid'] !== posix_geteuid()
            || $s['nlink'] !== 1 || $s['size'] < 1 || $s['size'] > $limit) self::reject();
        $raw = @file_get_contents($path);
        if (!is_string($raw) || strlen($raw) !== $s['size']) self::reject();
        return $raw;
    }

    private static function json(string $path): array
    {
        $v = json_decode(self::file($path, 4096), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($v)) self::reject();
        return $v;
    }

    // Do not return any paths or private lifecycle evidence. No Laravel/DB/CLI
    // bootstrapping from this reader; status reflects the completed release receipt.
    public static function read(string $root, string $app, string $token): ?array
    {
        if (!self::separateRoots($root, $app) || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) return null;
        $root = self::directory($root);
        $control = self::directory($root.'/control');
        $expected = self::file($control.'/status-token', 65);
        if (!preg_match('/\A[a-f0-9]{64}\n\z/D', $expected) || !hash_equals($expected, $token."\n")) return null;

        return self::readConfirmedState($root, $app, $control);
    }

    /**
     * Public presentation of the confirmed release tag only. Never require or
     * expose the status token, private paths, hashes, or any lifecycle metadata.
     * Unconfigured/legacy installations, in-flight releases and invalid private
     * state do not show a misleading version or break the page.
     */
    public static function publishedTag($root, string $app): ?string
    {
        if (!is_string($root) || $root === '' || !self::separateRoots($root, $app)) return null;
        try {
            $root = self::directory($root);
            $control = self::directory($root.'/control');
            $status = self::readConfirmedState($root, $app, $control);
            return $status['ready'] === true ? $status['tag'] : null;
        } catch (\Throwable $ignored) {
            return null;
        }
    }

    private static function separateRoots(string $root, string $app): bool
    {
        return $root !== '/' && $app !== '/' && realpath($app) === $app
            && $root !== $app && !str_starts_with($root, $app.'/') && !str_starts_with($app, $root.'/');
    }

    private static function readConfirmedState(string $root, string $app, string $control): array
    {
        $state = self::directory($root.'/state');
        $path = $state.'/deploy.lock';
        self::fileStat($path);
        $lock = fopen($path, 'rb');
        if ($lock === false) self::reject();
        try {
            $opened = fstat($lock);
            $s = self::fileStat($path);
            if (!$opened || $opened['ino'] !== $s['ino'] || $opened['dev'] !== $s['dev']
                || !flock($lock, LOCK_SH | LOCK_NB)) self::reject();
            $pending = ['schema'=>1,'ready'=>false,'request_id'=>null,'sequence'=>null,
                'tag'=>null,'commit'=>null,'manifest_sha256'=>null];
            $ledger = self::json($state.'/request-ledger.json');
            if (($ledger['schema']??null)!==1 || ($ledger['status']??null)!=='resolved') return $pending;
            $id = $ledger['request_id']??null;
            $sha = $ledger['commit']??null;
            $digest = $ledger['manifest_sha256']??null;
            $seq = $ledger['highest_sequence']??null;
            if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',$id)
                || !is_string($sha) || !preg_match('/\A[a-f0-9]{40}\z/D',$sha)
                || !is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/D',$digest)
                || !is_int($seq) || $seq<1 || $seq>2147483647) self::reject();
            $life = self::json($state.'/lifecycle-'.$id.'.json');
            $receipt = self::json($state.'/current-release.json');
            $tag = $life['published_tag']??null;
            if (!is_string($tag) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D',$tag)
                || str_contains($tag,'..') || str_ends_with($tag,'.lock')) self::reject();
            if (($life['schema']??null)!==1 || ($life['phase']??null)!=='succeeded'
                || ($life['request_id']??null)!==$id || ($life['commit']??null)!==$sha
                || ($life['manifest_sha256']??null)!==$digest || ($life['admission_confirmed_closed']??null)!==false
                || $receipt!==['schema'=>1,'request_id'=>$id,'commit'=>$sha,'manifest_sha256'=>$digest,'tag'=>$tag]
                || @lstat($state.'/application.pause')!==false || @lstat($app.'/.pgbt-maintenance')!==false
                || !hash_equals($digest,hash('sha256',self::file($control.'/previous-manifest.json',24*1024**2)))) return $pending;
            return ['schema'=>1,'ready'=>true,'request_id'=>$id,'sequence'=>$seq,'tag'=>$tag,'commit'=>$sha,'manifest_sha256'=>$digest];
        } finally {
            fclose($lock);
        }
    }

    private static function fileStat(string $path): array
    {
        clearstatcache(true,$path);
        $s=@lstat($path);
        if (!$s || ($s['mode'] & 0177777)!==0100600 || $s['uid']!==posix_geteuid() || $s['nlink']!==1) self::reject();
        return $s;
    }
}
