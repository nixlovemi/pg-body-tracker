<?php

namespace Tests\Feature\Deployment;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class DeploymentTagTest extends TestCase
{
    private ?string $privateRoot = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['deployment-status.display_source' => 'confirmed', 'deployment-status.manual_tag' => null]);
    }

    protected function tearDown(): void
    {
        if ($this->privateRoot !== null) {
            File::deleteDirectory($this->privateRoot);
        }

        parent::tearDown();
    }

    public function testUnconfiguredInstallationDoesNotInventAReleaseTag(): void
    {
        config(['deployment-status.private_root' => null]);

        $this->get(route('site.home'))->assertOk()->assertDontSee('data-deploy-tag=', false);
        $this->get(route('app.login'))->assertOk()->assertDontSee('data-deploy-tag=', false);
        $this->assertStringNotContainsString('data-deploy-tag=', view('layout.partials.copyright')->render());
    }

    public function testConfirmedTagIsVisibleInAllThreeLocationsWithoutExposingPrivateState(): void
    {
        $this->confirmedRelease();
        $label = 'data-deploy-tag="v1.2.3"';

        $this->get(route('site.home'))->assertOk()->assertSee($label, false)
            ->assertDontSee($this->privateRoot, false)->assertDontSee(str_repeat('b', 40), false);
        $this->get(route('app.login'))->assertOk()->assertSee($label, false)
            ->assertDontSee($this->privateRoot, false)->assertDontSee(str_repeat('b', 40), false);
        $footer = view('layout.partials.copyright')->render();
        $this->assertStringContainsString($label, $footer);
        $this->assertStringNotContainsString($this->privateRoot, $footer);
        $this->assertStringNotContainsString(str_repeat('b', 40), $footer);
    }

    public function testInvalidOrInterruptedDeploymentDoesNotShowAnUnconfirmedTag(): void
    {
        $this->confirmedRelease();
        $this->writeFixtureFile('control/previous-manifest.json', 'tampered');
        $this->get(route('site.home'))->assertOk()->assertDontSee('data-deploy-tag=', false);
        $this->get(route('app.login'))->assertOk()->assertDontSee('data-deploy-tag=', false);
        $this->assertStringNotContainsString('data-deploy-tag=', view('layout.partials.copyright')->render());
    }

    public function testManualTagIsVisibleInAllThreeLocationsWithoutAConfirmedReceipt(): void
    {
        config([
            'deployment-status.private_root' => null,
            'deployment-status.display_source' => 'manual',
            'deployment-status.manual_tag' => 'beta.4.2.1',
        ]);

        $label = 'data-deploy-tag="beta.4.2.1"';
        $this->get(route('site.home'))->assertOk()->assertSee($label, false);
        $this->get(route('app.login'))->assertOk()->assertSee($label, false);
        $this->assertStringContainsString($label, view('layout.partials.copyright')->render());
        $this->assertNull(\App\Support\DeploymentStatus::publishedTag(null, base_path()));
    }

    public function testConfirmedModeDoesNotFallBackToAStaleManualTag(): void
    {
        config([
            'deployment-status.private_root' => null,
            'deployment-status.manual_tag' => 'beta.4.2.1',
        ]);

        $this->assertStringNotContainsString('data-deploy-tag=', view('layout.partials.copyright')->render());

        $this->confirmedRelease();
        $this->assertStringContainsString('data-deploy-tag="v1.2.3"', view('layout.partials.copyright')->render());
    }

    public function testInvalidManualTagOrUnknownSourceIsNotDisplayed(): void
    {
        config(['deployment-status.display_source' => 'manual']);

        foreach ([null, '', '<script>', 'bad..tag', 'bad.lock', str_repeat('a', 81), "bad\n"] as $tag) {
            config(['deployment-status.manual_tag' => $tag]);
            $this->assertStringNotContainsString('data-deploy-tag=', view('layout.partials.copyright')->render());
        }

        config([
            'deployment-status.display_source' => 'unexpected',
            'deployment-status.manual_tag' => 'beta.4.2.1',
        ]);
        $this->assertStringNotContainsString('data-deploy-tag=', view('layout.partials.copyright')->render());
    }

    private function confirmedRelease(): void
    {
        $this->privateRoot = realpath(sys_get_temp_dir()).'/pgbt-tag-'.bin2hex(random_bytes(12));
        mkdir($this->privateRoot, 0700);
        mkdir($this->privateRoot.'/state', 0700);
        mkdir($this->privateRoot.'/control', 0700);

        $id = '11111111-1111-4111-8111-111111111111';
        $sha = str_repeat('b', 40);
        $manifest = 'test manifest';
        $digest = hash('sha256', $manifest);
        $this->writeFixtureFile('state/deploy.lock', '');
        $this->writeFixtureFile('control/previous-manifest.json', $manifest);
        $this->writeFixtureFile('state/request-ledger.json', json_encode([
            'schema' => 1, 'status' => 'resolved', 'highest_sequence' => 1,
            'request_id' => $id, 'commit' => $sha, 'manifest_sha256' => $digest,
        ], JSON_THROW_ON_ERROR));
        $this->writeFixtureFile('state/lifecycle-'.$id.'.json', json_encode([
            'schema' => 1, 'phase' => 'succeeded', 'request_id' => $id, 'commit' => $sha,
            'manifest_sha256' => $digest, 'published_tag' => 'v1.2.3', 'admission_confirmed_closed' => false,
        ], JSON_THROW_ON_ERROR));
        $this->writeFixtureFile('state/current-release.json', json_encode([
            'schema' => 1, 'request_id' => $id, 'commit' => $sha, 'manifest_sha256' => $digest,
            'tag' => 'v1.2.3',
        ], JSON_THROW_ON_ERROR));
        // No status-token file is needed for the public tag.
        config(['deployment-status.private_root' => $this->privateRoot]);
    }

    private function writeFixtureFile(string $path, string $content): void
    {
        $file = $this->privateRoot.'/'.$path;
        file_put_contents($file, $content);
        chmod($file, 0600);
    }
}
