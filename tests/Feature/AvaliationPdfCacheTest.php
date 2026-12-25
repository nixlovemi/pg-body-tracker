<?php

namespace Tests\Feature;

use App\Models\Avaliation;
use App\Models\AvaliationPdfCache;
use App\Models\Client;
use App\Models\User;
use App\Services\AvaliationPdfCacheService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AvaliationPdfCacheTest extends TestCase
{
    use RefreshDatabase;

    private const PDF_CONTENT = '%PDF-1.4 synthetic test content';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(now()->startOfSecond());
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGER]));

        Pdf::shouldReceive('loadView')->once()->andReturnSelf();
        Pdf::shouldReceive('output')->once()->andReturn(self::PDF_CONTENT);
    }

    /** @dataProvider readyVersionCounts */
    public function test_ready_versions_are_kept_when_within_the_retention_limit(int $existingCount): void
    {
        $avaliation = $this->createAvaliation();
        $existingVersions = [];
        for ($i = 0; $i < $existingCount; $i++) {
            $existingVersions[] = $this->createVersion($avaliation, 'ready', now()->subDays($i + 1)->toDateTimeString());
        }

        $current = app(AvaliationPdfCacheService::class)->ensureCurrentPdfCached($avaliation);

        $this->assertNotNull($current);
        $this->assertDatabaseCount('avaliation_pdf_caches', $existingCount + 1);
        foreach (array_merge($existingVersions, [$current]) as $version) {
            $this->assertDatabaseHas('avaliation_pdf_caches', ['id' => $version->id, 'status' => 'ready']);
            Storage::disk('local')->assertExists($version->storage_path);
        }
    }

    public function readyVersionCounts(): array
    {
        return [
            'fewer than three ready versions' => [1],
            'exactly three ready versions' => [2],
        ];
    }

    public function test_only_the_three_newest_ready_versions_of_the_current_avaliation_are_kept(): void
    {
        $avaliation = $this->createAvaliation();
        $tiedTime = now()->subDays(2)->toDateTimeString();
        $lowerId = $this->createVersion($avaliation, 'ready', $tiedTime);
        $newer = $this->createVersion($avaliation, 'ready', now()->subDay()->toDateTimeString());
        $higherId = $this->createVersion($avaliation, 'ready', $tiedTime);
        $oldest = $this->createVersion($avaliation, 'ready', now()->subDays(3)->toDateTimeString());
        $pending = $this->createVersion($avaliation, 'pending');
        $otherAvaliation = $this->createVersion($this->createAvaliation(), 'ready', $tiedTime);

        $current = app(AvaliationPdfCacheService::class)->ensureCurrentPdfCached($avaliation);

        $this->assertNotNull($current);
        $this->assertDatabaseCount('avaliation_pdf_caches', 5);
        foreach ([$current, $newer, $higherId, $pending, $otherAvaliation] as $version) {
            $this->assertDatabaseHas('avaliation_pdf_caches', ['id' => $version->id, 'status' => $version->status]);
            Storage::disk('local')->assertExists($version->storage_path);
        }
        foreach ([$lowerId, $oldest] as $version) {
            $this->assertDatabaseMissing('avaliation_pdf_caches', ['id' => $version->id]);
            Storage::disk('local')->assertMissing($version->storage_path);
        }
    }

    public function test_a_cleanup_failure_is_logged_and_the_generated_pdf_is_still_ready(): void
    {
        $avaliation = $this->createAvaliation();
        $oldest = $this->createVersion($avaliation, 'ready', now()->subDays(3)->toDateTimeString());
        $this->createVersion($avaliation, 'ready', now()->subDays(2)->toDateTimeString());
        $this->createVersion($avaliation, 'ready', now()->subDay()->toDateTimeString());

        $fakeDisk = Storage::disk('local');
        $disk = Mockery::mock($fakeDisk);
        $disk->shouldReceive('delete')->with($oldest->storage_path)->once()->andReturn(false);
        Storage::set('local', $disk);
        Log::spy();

        $service = app(AvaliationPdfCacheService::class);
        $current = $service->ensureCurrentPdfCached($avaliation);

        $this->assertNotNull($current);
        $this->assertTrue($service->isReadyCache($current->fresh()));
        $this->assertSame(self::PDF_CONTENT, $fakeDisk->get($current->storage_path));
        $this->assertDatabaseHas('avaliation_pdf_caches', ['id' => $oldest->id, 'status' => 'ready']);
        $fakeDisk->assertExists($oldest->storage_path);
        Log::shouldHaveReceived('warning')->once()->with(
            'Failed to clean up old PDF cache versions',
            Mockery::on(fn (array $context) => $context['avaliationId'] === $avaliation->id
                && $context['cacheId'] === $current->id
                && $context['exception'] instanceof RuntimeException)
        );
        Log::shouldNotHaveReceived('debug', ['Failed to cache PDF', Mockery::any()]);
    }

    private function createAvaliation(): Avaliation
    {
        $client = Client::factory()->create(['user_id' => auth()->id()]);

        return Avaliation::factory()->create(['client_id' => $client->id]);
    }

    private function createVersion(Avaliation $avaliation, string $status, ?string $generatedAt = null): AvaliationPdfCache
    {
        $hash = hash('sha256', uniqid());
        $path = "avaliation-pdfs/{$avaliation->id}/{$hash}.pdf";
        Storage::disk('local')->put($path, self::PDF_CONTENT);

        return AvaliationPdfCache::create([
            'avaliation_id' => $avaliation->id,
            'snapshot_hash' => $hash,
            'storage_path' => $path,
            'status' => $status,
            'generated_at' => $generatedAt,
        ]);
    }
}
