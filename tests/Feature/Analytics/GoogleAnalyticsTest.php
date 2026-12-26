<?php

namespace Tests\Feature\Analytics;

use Illuminate\Routing\Route;
use Tests\TestCase;

final class GoogleAnalyticsTest extends TestCase
{
    private const SCRIPT = 'https://www.googletagmanager.com/gtag/js?id=';

    public function testProductionSiteUsesExistingSiteStream(): void
    {
        $this->app->instance('env', 'production');

        $response = $this->get(route('site.home'));

        $response->assertOk()->assertSee('G-EN2Y0DK5RE', false)
            ->assertDontSee('G-J4EGCK5K6Z', false);
        $this->assertSame(1, substr_count($response->getContent(), self::SCRIPT));
    }

    public function testProductionLoginUsesExistingApplicationStream(): void
    {
        $this->app->instance('env', 'production');

        $response = $this->get(route('app.login'));

        $response->assertOk()->assertSee('G-J4EGCK5K6Z', false)
            ->assertDontSee('G-EN2Y0DK5RE', false);
        $this->assertSame(1, substr_count($response->getContent(), self::SCRIPT));
    }

    public function testAnalyticsIsOmittedInTesting(): void
    {
        $this->get(route('site.home'))->assertOk()->assertDontSee(self::SCRIPT, false);
        $this->get(route('app.login'))->assertOk()->assertDontSee(self::SCRIPT, false);
    }

    public function testProductionQueryBearingPageDoesNotLoadAnalytics(): void
    {
        $this->app->instance('env', 'production');
        $this->get(route('site.home', ['token' => 'test-token']))
            ->assertOk()->assertDontSee(self::SCRIPT, false);
    }

    public function testSignedAndPatientRoutesAreExcluded(): void
    {
        $this->app->instance('env', 'production');
        foreach ([
            ['admin/resetPwd/{idKey}', 'app.resetPwd'],
            ['admin/client/view/{codedId}', 'app.client.view'],
            ['admin/avaliation/viewReport/{codedId}', 'app.avaliation.viewReport'],
            ['admin/checkin/followup/{configCodedId}', 'app.checkin.followup.form'],
        ] as [$uri, $name]) {
            $this->bindRoute($uri, $name);
            $this->assertStringNotContainsString(self::SCRIPT, $this->partial());
        }
    }

    public function testGenericAppPageUsesCanonicalMetadataAndExplicitPageView(): void
    {
        $this->app->instance('env', 'production');
        $this->bindRoute('admin/avaliation', 'app.avaliation.index');
        $html = $this->partial();

        $this->assertStringContainsString(self::SCRIPT, $html);
        $this->assertStringContainsString('app.avaliation.index', $html);
        $this->assertStringContainsString('send_page_view: false', $html);
        $this->assertStringContainsString("gtag('event', 'page_view'", $html);
        $this->assertStringNotContainsString('document.title', $html);
        $this->assertStringNotContainsString('window.location.href', $html);
    }

    public function testConfigurationCanOverrideOrDisableMeasurementId(): void
    {
        $this->app->instance('env', 'production');
        $this->bindRoute('admin/dashboard', 'app.dashboard.index');
        config(['services.analytics.app.measurement_id' => 'G-TEST123']);
        $this->assertStringContainsString('G-TEST123', $this->partial());

        config(['services.analytics.app.measurement_id' => '']);
        $this->assertStringNotContainsString(self::SCRIPT, $this->partial());

        config(['services.analytics.app.measurement_id' => 'invalid<script>']);
        $this->assertStringNotContainsString(self::SCRIPT, $this->partial());
    }

    private function bindRoute(string $uri, string $name): void
    {
        $route = new Route(['GET'], $uri, static function () {});
        $route->name($name);
        request()->setRouteResolver(static function () use ($route) {
            return $route;
        });
    }

    private function partial(): string
    {
        return view('layout.partials.google-analytics', ['analyticsContext' => 'app'])->render();
    }
}
