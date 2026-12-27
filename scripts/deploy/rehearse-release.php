<?php
declare(strict_types=1);
// Complete file/lifecycle rehearsal. Synthetic DB and health adapter ONLY.
// No Laravel bootstrap, external network, credentials or production mode.
if (PHP_SAPI !== 'cli') exit(64);
umask(0077);
ini_set('display_errors','0'); ini_set('log_errors','0');
foreach (['runtime-validation','request-validation','private-release-state','overlay-planning',
    'overlay-transaction','verified-overlay','migration-gate','lifecycle'] as $file) require __DIR__.'/'.$file.'.php';

function fixtureJson(string $p,int $max=MAX_MANIFEST): array {
    strictPrivateFile($p);
    $v=json_decode(boundedRegular($p,$max),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($v)) bad();
    return $v;
}
function fixtureMarker(string $p,string $value,bool $create): void {
    if (txStat($p)===false) {
        if (!$create) bad();
        txWrite($p,$value);
    }
    strictPrivateFile($p);
    if (boundedRegular($p,128)!==$value) bad();
}
function fixtureUnmark(string $p,string $value): void {
    fixtureMarker($p,$value,false);
    if (!unlink($p)) bad();
}
final class ReleaseFixtureDriver implements LifecycleDriver {
    public function __construct(private string $app,private string $private,private string $backup,
        private array $ledger,private array $policy,private array $context,private array $approval,
        private int $device,private int $cap,private string $fault) {}
    private function pause(): string { return $this->private.'/state/application.pause'; }
    private function web(): string { return $this->app.'/.pgbt-maintenance'; }
    private function db(): string { return $this->private.'/state/fixture-database.json'; }
    public function closeAdmission(): void {
        fixtureMarker($this->pause(),"sandbox-paused\n",true);
        fixtureMarker($this->web(),"sandbox-maintenance\n",true);
    }
    public function verifyClosed(): void {
        fixtureMarker($this->pause(),"sandbox-paused\n",false);
        fixtureMarker($this->web(),"sandbox-maintenance\n",false);
    }
    public function applyOverlay(): void {
        [$plan,$replan]=approvedOverlayPlan($this->private,$this->app,$this->context,$this->policy,$this->device,$this->cap);
        txApply($this->backup,$this->app,$this->context['stage'],$this->context['files'],$plan,$this->policy,
            $replan,$this->device,$this->fault==='overlay-kill'?2:null);
    }
    public function migrationSnapshot(): array { return migrationSnapshot(fixtureJson($this->db())); }
    public function migrate(): void {
        // Simulated schema/ledger only; intentionally never executes packaged PHP.
        $plan=verifyMigrationApproval($this->approval,$this->ledger,migrationFiles($this->context['files']),$this->migrationSnapshot());
        $after=$plan['after'];
        if ($this->fault==='migration-fail') $after=['schema_sha256'=>str_repeat('d',64),'applied'=>$this->migrationSnapshot()['applied']];
        txWrite($this->db(),txJson($after),true);
        if ($this->fault==='migration-fail') bad();
        if ($this->fault==='migration-kill') exit(75);
    }
    public function refreshCaches(): void {
        // Model a private cache receipt; real Laravel cache commands are separately tested.
        txWrite($this->private.'/state/fixture-cache.json',txJson(['commit'=>$this->ledger['commit']]));
    }
    private function verifyRuntime(): void {
        foreach ($this->context['files'] as $path=>$f)
            if (!txSame(inspect($this->app,$path),txAfter($f))) bad();
        if (fixtureJson($this->private.'/state/fixture-cache.json')!==['commit'=>$this->ledger['commit']]) bad();
    }
    public function checkInternalHealth(): void { $this->verifyClosed(); $this->verifyRuntime(); }
    public function openWeb(): void {
        fixtureUnmark($this->web(),"sandbox-maintenance\n");
        if ($this->fault==='open-kill') exit(75);
    }
    public function checkExternalHealth(): void {
        fixtureMarker($this->pause(),"sandbox-paused\n",false);
        if (txStat($this->web())!==false || $this->fault==='health-fail') bad();
        $this->verifyRuntime();
    }
    public function resumeScheduler(): void { fixtureUnmark($this->pause(),"sandbox-paused\n"); }
}
function fixtureLifecycleState(string $path,array $ledger): ?array {
    if (txStat($path)===false) return null;
    $v=fixtureJson($path,4096);
    if (!exactKeys($v,['schema','request_id','commit','manifest_sha256','phase','database_boundary_crossed',
            'admission_confirmed_closed','published_tag']) || $v['schema']!==1
        || $v['request_id']!==$ledger['request_id'] || $v['commit']!==$ledger['commit']
        || $v['manifest_sha256']!==$ledger['manifest_sha256']
        || !in_array($v['phase'],['closing_admission','prechecking','overlay_applying','overlay_applied','migration_started',
            'migration_verified','checking_internal_health','opening_web','resuming_scheduler','succeeded',
            'failed_after_migration','failed_before_migration','recovered_code'],true)
        || !is_bool($v['database_boundary_crossed']) || !is_bool($v['admission_confirmed_closed'])
        || ($v['phase']==='succeeded' ? (!validTag($v['published_tag']) || !str_starts_with($v['published_tag'],'fixture-')) : $v['published_tag']!==null)) bad();
    if (in_array($v['phase'],['migration_started','failed_after_migration'],true) && !$v['database_boundary_crossed']) bad();
    if (in_array($v['phase'],['closing_admission','prechecking','overlay_applying','overlay_applied','failed_before_migration','recovered_code'],true)
        && $v['database_boundary_crossed']) bad();
    return $v;
}
$deploy=null; $application=null;
try {
    $o=getopt('', ['sandbox-root:','apply','status','recover','watchdog','fault:','max-private-kib:']);
    $actions=array_intersect(['apply','status','recover','watchdog'],array_keys($o));
    if (count($actions)!==1 || !is_string($o['sandbox-root']??null)) bad();
    $action=reset($actions);
    $sandbox=privateDir($o['sandbox-root']);
    fixtureMarker($sandbox.'/.pgbt-release-fixture',"PGBT_RELEASE_FIXTURE_V1\n",false);
    $app=privateDir($sandbox.'/app'); $private=privateDir($sandbox.'/private');
    $device=txRootId($app)['dev']; txDir($app,$device);
    $state=privateDir($private.'/state'); $control=privateDir($private.'/control');
    $backups=privateDir($private.'/backups');
    $deploy=rehearsalLock($state.'/deploy.lock');
    $ledgerPath=$state.'/request-ledger.json'; strictPrivateFile($ledgerPath);
    $ledger=readLedger($ledgerPath);
    if ($ledger['status']!=='prepared_local') bad();
    $path=$state.'/lifecycle-'.$ledger['request_id'].'.json';
    $backup=$backups.'/overlay-'.$ledger['request_id'];
    $life=fixtureLifecycleState($path,$ledger);
    $web=$app.'/.pgbt-maintenance'; $pause=$state.'/application.pause';
    if ($action==='status') {
        $ready=($life['phase']??null)==='succeeded' && txStat($web)===false && txStat($pause)===false;
        if ($ready) {
            try {
                $prepared=privateDir(privateDir($private.'/staging').'/verified-'.$ledger['request_id']);
                $manifestPath=$prepared.'/manifest.json'; strictPrivateFile($manifestPath);
                $m=jsonFile($manifestPath,$ledger['manifest_sha256']);
                if ($m['commit']!==$ledger['commit'] || $m['tag']!==$life['published_tag']) bad();
                foreach (manifestFiles($m,jsonFile(__DIR__.'/runtime-policy.json')) as $name=>$file)
                    if (!txSame(inspect($app,$name),txAfter($file))) bad();
            } catch (Throwable $ignored) { $ready=false; }
        }
        echo txJson(['schema'=>1,'ready'=>$ready,'phase'=>$life['phase']??'prepared_local',
            'tag'=>$ready?$life['published_tag']:null,'commit'=>$ready?$ledger['commit']:null,
            'request_id'=>$ledger['request_id'],'database_boundary_crossed'=>$life['database_boundary_crossed']??false]);
        exit(0);
    }
    $application=rehearsalLock($state.'/application.lock');
    $policy=jsonFile(__DIR__.'/runtime-policy.json');
    if ($action==='watchdog' || $action==='recover') {
        if ($life===null || $life['phase']==='succeeded') bad();
        // Never reopen or re-execute a partially completed deploy.
        fixtureMarker($pause,"sandbox-paused\n",true);
        fixtureMarker($web,"sandbox-maintenance\n",true);
        if ($action==='watchdog') { echo "REHEARSAL ADMISSION CLOSED\n"; exit(0); }
        if ($life['database_boundary_crossed']) bad();
        $approval=fixtureJson($control.'/migration-approval.json');
        if (($approval['request_id']??null)!==$ledger['request_id'] || ($approval['manifest_sha256']??null)!==$ledger['manifest_sha256']
            || migrationSnapshot($approval['before'])!==migrationSnapshot(fixtureJson($state.'/fixture-database.json'))) bad();
        if (txStat($backup)!==false) {
            $phase=fixtureJson(privateDir($backup).'/phase.json',4096);
            if (($phase['phase']??null)==='backing_up') bad(); // no live writes, preserve evidence
            txRollback($backup,$app,$policy,$ledger,$device,null);
        }
        lifecycleRecord($path,$ledger,'recovered_code',false,true);
        echo "REHEARSAL CODE RECOVERED; ADMISSION REMAINS CLOSED\n";
        exit(0);
    }
    if ($life!==null || txStat($backup)!==false || txStat($web)!==false || txStat($pause)!==false) bad();
    $fault=$o['fault']??'none';
    if (!in_array($fault,['none','overlay-kill','migration-fail','migration-kill','open-kill','health-fail'],true)) bad();
    $cap=$o['max-private-kib']??'4194304';
    if (!is_string($cap) || !preg_match('/\A[1-9][0-9]{0,6}\z/D',$cap) || (int)$cap>4194304) bad();
    $context=verifiedFixtureOverlay($private,$app,$ledger,$policy);
    $approval=fixtureJson($control.'/migration-approval.json');
    $driver=new ReleaseFixtureDriver($app,$private,$backup,$ledger,$policy,$context,$approval,$device,(int)$cap,$fault);
    runLifecycle($path,$ledger,$context['request']['tag'],migrationFiles($context['files']),$approval,$driver);
    echo "REHEARSAL RELEASE SUCCEEDED\n";
} catch (Throwable $error) {
    fwrite(STDERR,"Release rehearsal rejected; review private state.\n"); exit(1);
} finally {
    if (is_resource($application)) fclose($application);
    if (is_resource($deploy)) fclose($deploy);
}
