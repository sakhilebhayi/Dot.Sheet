<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Owner, 2026-12-15: every search box looks like the header's search pill (dot-ui .dsr-filter). This file belongs to the
 * platform: tests/Feature/DotUiDriftTest.php is shipped by dot-ui and overwritten on every sync, so the pill's guard lives here.
 */
class SearchPillTest extends TestCase
{
    /**
     * Owner, 2026-12-15: every search box looks like the header's search pill. Since dot-ui 0.7.0 the in-page filter
     * (.dsr-filter) is that pill without the arrow; every search input Sheet writes uses it, and the ruled-field rules
     * (one line under the text) leave it alone.
     */
    public function test_every_in_page_search_box_is_the_header_pill(): void
    {
        $this->assertStringStartsWith('0.7.', (string) file(base_path('dot-ui/VERSION'))[1]);

        $css = (string) file_get_contents(base_path('public/dot-ui/css/dot-search.css'));
        $this->assertMatchesRegularExpression('/\.dsr-filter\s*\{[^}]*height:\s*var\(--dsr-h\)[^}]*border-radius:\s*var\(--dsr-radius\)/s', $css);

        $plain = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('resources/views'))) as $file) {
            $path = $file->getPathname();
            if (! str_ends_with($path, '.blade.php') || str_contains($path, '/components/dot/')) {
                continue;
            }
            preg_match_all('/<input\b[^>]*>/s', (string) file_get_contents($path), $inputs);
            foreach ($inputs[0] as $input) {
                if (str_contains($input, 'type="search"') && ! str_contains($input, 'dsr-filter')) {
                    $plain[] = $file->getFilename();
                }
            }
        }
        $this->assertSame([], $plain, 'a search box that is not the pill: give it the dsr-filter class or use <x-dot.filter-search>');

        $grid = (string) file_get_contents(base_path('resources/css/dot-grid.css'));
        $pages = (string) file_get_contents(base_path('resources/css/dot-pages.css'));
        $this->assertStringContainsString('.dock-form input:not(.dsr-filter) {', $grid);
        $this->assertStringContainsString('.start-line input:not(.dsr-filter) {', $pages);
    }
}
