<?php
declare(strict_types=1);
// Synthetic test driver. Do not install in deployment control.
umask(0077);
$base=dirname(__DIR__,2).'/deploy/';
foreach (['runtime-validation','request-validation','private-release-state','overlay-transaction','migration-gate','lifecycle','laravel-lifecycle'] as $f)
    require $base.$f.'.php';
function check(bool $condition): void { if (!$condition) throw new LogicException('fixture assertion failed'); }
final class FixtureDriver implements LifecycleDriver {
    public array $events=[];
    public bool $closed=false;
    public bool $paused=false;
    public array $snapshot;
    public function __construct(public string $path,public array $before,public array $after,public string $fault) {
        $this->snapshot=$before;
    }
    private function step(string $name): void {
        $this->events[]=$name;
        if ($this->fault===$name) throw new RuntimeException('fixture failure');
    }
    public function closeAdmission(): void { $this->step('close'); $this->closed=$this->paused=true; }
    public function verifyClosed(): void { check($this->closed && $this->paused); }
    public function applyOverlay(): void { $this->step('overlay'); }
    public function migrationSnapshot(): array { $this->step('snapshot'); return $this->snapshot; }
    public function migrate(): void {
        $state=jsonFile($this->path);
        check($state['phase']==='migration_started' && $state['database_boundary_crossed']);
        $this->verifyClosed();
        // A partial DB effect may precede a thrown failure.
        $this->snapshot=match ($this->fault) {
            'migrate'=>['schema_sha256'=>str_repeat('d',64),'applied'=>$this->before['applied']],
            'post-schema'=>['schema_sha256'=>str_repeat('d',64),'applied'=>$this->after['applied']],
            default=>$this->after,
        };
        $this->step('migrate');
        if ($this->fault==='kill') exit(75);
    }
    public function refreshCaches(): void { $this->step('cache'); }
    public function checkInternalHealth(): void { $this->verifyClosed(); $this->step('internal'); }
    public function openWeb(): void { check($this->paused); $this->closed=false; $this->step('open'); }
    public function checkExternalHealth(): void { check(!$this->closed && $this->paused); $this->step('external'); }
    public function resumeScheduler(): void { $this->step('resume'); $this->paused=false; }
}
$root=$argv[1]; $fault=$argv[2];
$ledger=['status'=>'prepared_local','request_id'=>'11111111-1111-4111-8111-111111111111','commit'=>str_repeat('f',40),'manifest_sha256'=>str_repeat('e',64)];
$old='2024_01_01_000001_create_fixture_table';
$new='2024_01_02_000002_add_fixture_column';
$target=[$old=>str_repeat('a',64),$new=>str_repeat('b',64)];
$before=['schema_sha256'=>str_repeat('a',64),'applied'=>[$old=>3]];
$after=['schema_sha256'=>str_repeat('b',64),'applied'=>[$old=>3,$new=>4]];
$approval=['schema'=>1,'request_id'=>$ledger['request_id'],'manifest_sha256'=>$ledger['manifest_sha256'],
    'before'=>$before,'applied_files'=>[$old=>$target[$old]],'pending'=>[$new],
    'after_schema_sha256'=>$after['schema_sha256'],'database_backup_sha256'=>str_repeat('c',64)];
if ($fault==='no-pending') {
    $before=$after;
    $approval['before']=$before; $approval['applied_files']=$target; $approval['pending']=[];
}
$path=$root.'/lifecycle.json';
$driver=new FixtureDriver($path,$before,$after,$fault);
if ($fault==='pre-schema') $driver->snapshot['schema_sha256']=str_repeat('e',64);
if ($fault==='historical-hash') $approval['applied_files'][$old]=str_repeat('f',64);
if ($fault==='unapproved-pending') $approval['pending']=[];
if ($fault==='unknown-ledger') $driver->snapshot['applied']['2024_01_03_000001_untracked']=3;
$failed=false;
try { runLifecycle($path,$ledger,'fixture-lifecycle',$target,$approval,$driver); }
catch (RuntimeException $e) { $failed=true; }
$state=jsonFile($path);
$success=in_array($fault,['success','no-pending'],true);
$afterBoundary=in_array($fault,['migrate','post-schema','cache','internal','open','external','resume'],true);
check($failed!==$success);
check($state['phase']===($success?'succeeded':($afterBoundary?'failed_after_migration':'failed_before_migration')));
check($state['published_tag']===($success?'fixture-lifecycle':null));
check($driver->paused===!$success && $driver->closed===!$success);
check($state['database_boundary_crossed']===($afterBoundary || $fault==='success'));
if ($success) {
    check($driver->snapshot===$after);
    check($driver->events===array_merge(['close','snapshot','overlay','snapshot'],$fault==='success'?['migrate']:[],
        ['snapshot','cache','internal','open','external','resume']));
}
if (in_array($fault,['pre-schema','historical-hash','unapproved-pending','unknown-ledger'],true))
    check(!in_array('overlay',$driver->events,true));
if (!$afterBoundary && !$success) check(!in_array('migrate',$driver->events,true));
$events=$driver->events;
try { runLifecycle($path,$ledger,'fixture-lifecycle',$target,$approval,$driver); throw new LogicException('replay allowed'); } catch (RuntimeException $e) {}
check($events===$driver->events);
// No arbitrary command or recovery rollback command can be invoked.
$got=[];
lifecycleArtisan('migrate',static function($n,$a) use (&$got) { $got=[$n,$a]; return 0; });
check($got===['migrate',['--force'=>true]]);
try { lifecycleArtisan('migrate:rollback',static fn()=>0); throw new LogicException('rollback allowed'); } catch (RuntimeException $e) {}
try { lifecycleArtisan('view-clear',static fn()=>1); throw new LogicException('failure ignored'); } catch (RuntimeException $e) {}
echo "fixture ok\n";
