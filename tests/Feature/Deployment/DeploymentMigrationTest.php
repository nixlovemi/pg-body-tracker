<?php
declare(strict_types=1);

namespace Tests\Feature\Deployment;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

require_once dirname(__DIR__,3).'/scripts/deploy/runtime-validation.php';
require_once dirname(__DIR__,3).'/scripts/deploy/request-validation.php';
require_once dirname(__DIR__,3).'/scripts/deploy/migration-gate.php';
require_once dirname(__DIR__,3).'/scripts/deploy/laravel-lifecycle.php';
require_once dirname(__DIR__,3).'/scripts/deploy/server-adapter.php';

class DeploymentMigrationTest extends TestCase
{
    public function testServerAdapterBindsDatabaseAndMigrationPaths(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $identity=\deploymentDbIdentity(DB::connection()->getPdo());
        $this->assertSame(DB::connection()->getPdo(),\deploymentConnection(app(),'testing',$identity));
        $target=[];
        foreach (glob(database_path('migrations/*.php')) as $file) $target[basename($file,'.php')]=hash_file('sha256',$file);
        ksort($target,SORT_STRING);
        \deploymentAssertMigrationFiles(app(),$target);
        \deploymentInternalHealth(app());
        $this->expectException(\RuntimeException::class);
        \deploymentConnection(app(),'testing',str_repeat('0',64));
    }

    public function testApprovedCommandAppliesPendingMigrationOnDisposableCiDatabase(): void
    {
        // Never run this DDL against a non-test database.
        $this->assertTrue(app()->environment('testing'));
        if (DB::connection()->getDatabaseName() !== 'pg_body_tracker_test') {
            $this->markTestSkipped('Requires the dedicated disposable CI database.');
        }
        $this->assertTrue(Schema::hasTable('migrations'));
        $files=glob(database_path('migrations/*.php'));
        $applied=DB::table('migrations')->pluck('migration')->all();
        foreach ($files as $file) $this->assertContains(basename($file,'.php'),$applied);
        $name='2099_01_01_000001_create_pgbt009_fixture_table';
        $table='pgbt009_fixture_table';
        $this->assertNotContains($name,$applied);
        $this->assertFalse(Schema::hasTable($table));
        $dir=sys_get_temp_dir().'/pgbt-migration-'.bin2hex(random_bytes(8));
        mkdir($dir,0700);
        $file=$dir.'/'.$name.'.php';
        file_put_contents($file, <<<'MIGRATION'
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up() { Schema::create('pgbt009_fixture_table', function (Blueprint $table) { $table->id(); }); }
    public function down() { throw new \RuntimeException('Deployment must never call down'); }
};
MIGRATION
        );
        $migrator=app('migrator');
        $migrator->path($dir);
        try {
            $before=null;
            $version=DB::selectOne('SELECT VERSION() AS version')->version;
            $audit=file_get_contents(base_path('scripts/migration-schema-audit.sql'));
            if (stripos($version,'MariaDB')!==false) {
                $before=\mariaMigrationSnapshot(DB::connection()->getPdo(),$audit);
                $this->assertSame($before,\mariaMigrationSnapshot(DB::connection()->getPdo(),$audit));
            }
            \lifecycleArtisan('migrate',static fn($command,$arguments)=>Artisan::call($command,$arguments));
            $this->assertTrue(Schema::hasTable($table));
            $this->assertEquals(1, DB::table('migrations')->where('migration',$name)->count());
            if ($before!==null) {
                $after=\mariaMigrationSnapshot(DB::connection()->getPdo(),$audit);
                $this->assertNotSame($before['schema_sha256'],$after['schema_sha256']);
                $this->assertSame(max($before['applied'])+1,$after['applied'][$name]);
            }
            \lifecycleArtisan('migrate',static fn($command,$arguments)=>Artisan::call($command,$arguments));
            $this->assertEquals(1, DB::table('migrations')->where('migration',$name)->count());
        } finally {
            // Test fixture cleanup only, not the deployment implementation.
            Schema::dropIfExists($table);
            DB::table('migrations')->where('migration',$name)->delete();
            unlink($file);
            rmdir($dir);
        }
    }
}
