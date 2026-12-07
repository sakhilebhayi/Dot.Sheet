<?php

namespace Dot\Connect\Tests;

use Dot\Connect\DotConnectServiceProvider;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Plumbing for the package's own suite. It runs inside whichever host holds the package (InfoDot, a platform): the host
 * supplies the framework and a database, the test supplies a stand-in for InfoDot. The package's service provider is
 * registered here so the suite does not depend on how the host loads it. Here the platform under test is `files`.
 */
abstract class DotConnectTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->app->register(DotConnectServiceProvider::class);
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();

        // The package's own table: created here when the host's migration run happened before the provider was registered.
        if (! Schema::hasTable('dotconnect_events')) {
            $this->artisan('migrate', ['--path' => dirname(__DIR__).'/database/migrations', '--realpath' => true, '--no-interaction' => true]);
        }

        config([
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'files',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'files-test-secret',
            'dotconnect.events' => true,
        ]);

        $this->hub = (new FakeHub)->install();
    }

    /** @param  array<string, mixed>  $claims */
    protected function withPass(array $claims = [], array $header = []): static
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass($claims, $header), 'Accept' => 'application/json']);
    }
}
