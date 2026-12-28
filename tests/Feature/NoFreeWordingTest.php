<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Owner rule: no page says "free" (no price talk anywhere). The sign-in and sign-up pages said
 * "Sign up free" and "it's free" until 2026-12-14.
 */
class NoFreeWordingTest extends TestCase
{
    /** Uses of the word that are not about price. */
    private const ALLOWED = ['gluten-free'];

    public function test_the_sign_in_and_sign_up_pages_do_not_say_free(): void
    {
        foreach (['/login', '/register'] as $page) {
            $response = $this->get($page);

            if ($response->status() !== 200) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', strip_tags($response->getContent()), "$page says free");
        }
    }

    public function test_no_view_says_free(): void
    {
        $found = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            foreach (preg_split('/\R/', $file->getContents()) as $number => $line) {
                if (preg_match('/\bfree\b/i', str_ireplace(self::ALLOWED, '', $line)) === 1) {
                    $found[] = $file->getRelativePathname().':'.($number + 1);
                }
            }
        }

        $this->assertSame([], $found, 'A view says "free": '.implode(', ', $found));
    }
}
