<?php
declare(strict_types=1);

// State machine only. No production driver, no remote calls, no subprocess.
// Caller supplies trusted driver under permanent deployment + application locks.
interface LifecycleDriver {
    public function closeAdmission(): void;
    public function verifyClosed(): void;
    public function applyOverlay(): void;
    public function migrationSnapshot(): array;
    public function migrate(): void;
    public function refreshCaches(): void;
    public function checkInternalHealth(): void;
    public function openWeb(): void;
    public function checkExternalHealth(): void;
    public function resumeScheduler(): void;
}
function lifecycleRecord(string $path,array $ledger,string $phase,bool $dbBoundary,bool $closed,?string $tag=null): void {
    // Only final state may expose the release identity as published. Private file.
    txWrite($path,txJson(['schema'=>1,'request_id'=>$ledger['request_id'],'commit'=>$ledger['commit'],
        'manifest_sha256'=>$ledger['manifest_sha256'],'phase'=>$phase,
        'database_boundary_crossed'=>$dbBoundary,'admission_confirmed_closed'=>$closed,
        'published_tag'=>$phase==='succeeded'?$tag:null]),txStat($path)!==false);
}
function runLifecycle(string $path,array $ledger,string $tag,array $target,array $approval,LifecycleDriver $driver): void {
    // Initial integration is restricted to prepared fixture requests.
    if (txStat($path)!==false || $ledger['status']!=='prepared_local' || !validRequestId($ledger['request_id'])
        || !isSha($ledger['commit'],40) || !isSha($ledger['manifest_sha256']) || !validTag($tag)
        || !str_starts_with($tag,'fixture-')) bad();
    $boundary=false; $closed=false;
    lifecycleRecord($path,$ledger,'closing_admission',false,false);
    try {
        $driver->closeAdmission(); $driver->verifyClosed(); $closed=true;
        lifecycleRecord($path,$ledger,'prechecking',false,true);
        $plan=verifyMigrationApproval($approval,$ledger,$target,$driver->migrationSnapshot());
        lifecycleRecord($path,$ledger,'overlay_applying',false,true);
        $driver->applyOverlay(); $driver->verifyClosed();
        lifecycleRecord($path,$ledger,'overlay_applied',false,true);
        // Recheck actual DB after overlay and immediately before migration.
        if ($plan!==verifyMigrationApproval($approval,$ledger,$target,$driver->migrationSnapshot())) bad();
        if ($plan['pending']) {
            // Persist before calling: DDL can partially commit or process can die.
            lifecycleRecord($path,$ledger,'migration_started',true,true);
            $boundary=true;
            $driver->migrate();
        }
        if (migrationSnapshot($driver->migrationSnapshot())!==$plan['after']) bad();
        lifecycleRecord($path,$ledger,'migration_verified',$boundary,true);
        $driver->refreshCaches(); $driver->verifyClosed();
        lifecycleRecord($path,$ledger,'checking_internal_health',$boundary,true);
        $driver->checkInternalHealth(); $driver->verifyClosed();
        // Scheduler remains paused during external smoke. Never claim success
        // on a partial opening. A killed process here requires operator recovery.
        lifecycleRecord($path,$ledger,'opening_web',$boundary,false);
        $closed=false; $driver->openWeb();
        $driver->checkExternalHealth();
        lifecycleRecord($path,$ledger,'resuming_scheduler',$boundary,false);
        $driver->resumeScheduler();
        lifecycleRecord($path,$ledger,'succeeded',$boundary,false,$tag);
    } catch (Throwable $e) {
        $closed=false;
        try { $driver->closeAdmission(); $driver->verifyClosed(); $closed=true; } catch (Throwable $ignored) {}
        lifecycleRecord($path,$ledger,$boundary?'failed_after_migration':'failed_before_migration',$boundary,$closed);
        // Do not replay, undo DDL, or automatically reopen on failure.
        bad();
    }
}
