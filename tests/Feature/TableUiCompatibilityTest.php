<?php

namespace Tests\Feature;

use Tests\TestCase;

class TableUiCompatibilityTest extends TestCase
{
    public function testTablesSelectTheBootstrap4View(): void
    {
        $this->assertSame('bootstrap-4', config('laravel-table.ui'));
        $this->assertTrue(view()->exists('laravel-table::bootstrap-4.table'));
    }

    public function testEveryPackageIconIsAvailableInBothLoadedFontAwesome5Stylesheets(): void
    {
        $defaults = require base_path('vendor/okipa/laravel-table/config/laravel-table.php');
        $icons = config('laravel-table.icon');

        $expected = array_keys($defaults['icon']);
        $actual = array_keys($icons);
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);

        $stylesheets = [
            public_path('template/components/font-awesome-5/css/all.min.css'),
            public_path('template/start-bootstrap/vendor/fontawesome-free/css/all.min.css'),
        ];

        foreach ($stylesheets as $stylesheet) {
            $css = file_get_contents($stylesheet);
            $this->assertIsString($css);
            $this->assertStringContainsString('Font Awesome 5 Free', $css);

            foreach ($icons as $name => $markup) {
                $this->assertMatchesRegularExpression('/class="fas fa-[a-z0-9-]+/', $markup, $name);
                $this->assertStringNotContainsString('fa-solid', $markup, $name);
                preg_match('/class="fas (fa-[a-z0-9-]+)/', $markup, $matches);
                $this->assertStringContainsString('.' . $matches[1] . ':before', $css, $name);
            }
        }
    }
}
