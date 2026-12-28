<?php

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Listeners\ApplyConnectEvent;
use App\Models\Membership;
use App\Models\Spreadsheet;
use App\Policies\SpreadsheetPolicy;
use App\Services\AccountNotices;
use App\Services\Connect\SheetConnect;
use App\Services\InfoDot\SheetWorkReceiver;
use App\Services\Integrations\ForwardNoticesToNotify;
use App\Support\EssentialCron;
use App\Support\LockTolerant\DatabaseSessionHandler as LockTolerantSessionHandler;
use App\Support\LockTolerant\RateLimiter as LockTolerantRateLimiter;
use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\ReferenceOpener;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Events\ConnectEventReceived;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Jetstream\Events\TeamMemberAdded;
use Laravel\Jetstream\Events\TeamMemberUpdated;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    protected $policies = [
        Spreadsheet::class => SpreadsheetPolicy::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Actionable workflows W2: InfoDot process steps done here become workbooks (work contract 0.4.2).
        $this->app->bind(WorkReceiver::class, SheetWorkReceiver::class);
        // EA-10 (P-11): a hit that cannot be counted because the database is busy no longer fails the request.
        // Extended, not rebound: the cache provider is deferred and would register its own limiter after this one.
        $this->app->extend(RateLimiter::class, fn ($limiter, $app) => new LockTolerantRateLimiter($app->make('cache')->driver($app['config']->get('cache.limiter'))));

        // R-81: what Dot.Sheet answers on the Connect routes every platform shares (summary, records, open).
        $this->app->bind(SummaryProvider::class, SheetConnect::class);
        $this->app->bind(RecordsProvider::class, SheetConnect::class);
        $this->app->bind(ReferenceOpener::class, SheetConnect::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        EssentialCron::listen();

        // R-81: changes to people and companies that InfoDot sends (only when Connect is switched on).
        Event::listen(ConnectEventReceived::class, ApplyConnectEvent::class);

        // EA-10 (P-11): the `database` session driver, retrying and then skipping a save the busy database refuses,
        // so a change that was saved is never answered with a 500. SESSION_DRIVER stays `database` on the host.
        Session::extend('database', fn ($app) => new LockTolerantSessionHandler(
            $app['db']->connection($app['config']->get('session.connection')),
            (string) $app['config']->get('session.table'),
            (int) $app['config']->get('session.lifetime'),
            $app,
        ));

        // /up answered 200 whenever PHP booted, even with the database down. The framework dispatches DiagnosingHealth
        // before it renders the page: a failing query turns the answer into a 500 (the exception text is never shown).
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));

        Event::listen(NotificationSent::class, ForwardNoticesToNotify::class);

        // EA-2 (E-07): people are told about changes to their company role and their security settings.
        Event::listen(TeamMemberAdded::class, fn ($e) => app(AccountNotices::class)->teamAdded($e->team, $e->user));
        Event::listen(TeamMemberUpdated::class, fn ($e) => app(AccountNotices::class)->teamRole($e->team, $e->user, (string) (Membership::query()->where('team_id', $e->team->id)->where('user_id', $e->user->id)->value('role') ?: 'member')));
        Event::listen(PasswordUpdatedViaController::class, fn ($e) => app(AccountNotices::class)->security($e->user, 'Your password was changed'));
        Event::listen(TwoFactorAuthenticationConfirmed::class, fn ($e) => app(AccountNotices::class)->security($e->user, 'Two-step sign-in was turned on'));
        Event::listen(TwoFactorAuthenticationDisabled::class, fn ($e) => app(AccountNotices::class)->security($e->user, 'Two-step sign-in was turned off'));

        // A Livewire component's later requests go to /livewire/update, not to the page's own route: the entitlement
        // check (R-50) has to follow them there, or an open panel would keep working after access ends.
        Livewire::addPersistentMiddleware([EnsureCompanyEntitled::class]);
    }
}
