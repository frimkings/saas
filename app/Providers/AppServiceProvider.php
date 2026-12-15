<?php

namespace App\Providers;

use App\Services\LicenseService;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantContextSnapshot;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register()
    {
        \App\Support\PublicFiles::configure();
        $this->app->bind(\App\Services\Messaging\SmsDriver::class, \App\Services\Messaging\Drivers\EazismsDriver::class);
        $this->app->scoped(
            \App\Support\Tenancy\TenantContext::class,
            fn () => new \App\Support\Tenancy\TenantContext()
        );
        // Caches price lists for the request; stock option pricing looks them up per eye.
        $this->app->scoped(\App\Services\OpticalLensPriceList::class);
        // Caches each clinic's active add-ons for the request; feature checks run many times per page.
        $this->app->scoped(\App\Services\ClinicAddonService::class);
        // Caches each clinic's current subscription for the request; middleware, menus and
        // feature checks ask for it dozens of times per page.
        $this->app->scoped(\App\Services\SubscriptionService::class);
        // Per-request lookups (clinic settings); workers and requests each start empty.
        $this->app->scoped(\App\Support\RequestMemo::class);
        // Database time per request for Platform → Usage (MeterClinicUsage).
        $this->app->scoped(\App\Support\Usage\UsageMeter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot()
    {
        $this->registerIndexedDateFilters();

        // One password rule everywhere a password is chosen: at least 6 characters, with letters and numbers.
        \Illuminate\Validation\Rules\Password::defaults(fn () => \Illuminate\Validation\Rules\Password::min(6)->letters()->numbers());

        // Kept report figures for past months refresh when a row dated in them changes.
        \Illuminate\Support\Facades\Event::listen(['eloquent.saved: *', 'eloquent.deleted: *'], function (string $event, array $payload): void {
            if (($payload[0] ?? null) instanceof \Illuminate\Database\Eloquent\Model) \App\Support\FinanceCache::touched($payload[0]);
        });

        $attachLicenseGuard = function ($connection): void {
            $connection->beforeExecuting(function ($sql): void {
                app(\App\Support\Licensing\ClinicWriteGuard::class)->check($sql);
            });
        };
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class,
            fn ($event) => $attachLicenseGuard($event->connection));
        foreach (\Illuminate\Support\Facades\DB::getConnections() as $connection) $attachLicenseGuard($connection);
        \Illuminate\Support\Facades\DB::listen(function ($query): void {
            if (\App\Support\Usage\UsageMeter::enabled()) app(\App\Support\Usage\UsageMeter::class)->addQuery((float) $query->time);
        });
        // Every queued job carries the authenticated clinic/branch in its payload.
        // Workers re-authorize it before processing and always clear it afterward.
        // Platform jobs that name their own clinic carry none: the admin's current clinic
        // means nothing to them and would be refused by the worker.
        Queue::createPayloadUsing(function ($connection, $queue, array $payload): array {
            // At this point commandName is still the job object (a class name for string jobs).
            $job = $payload['data']['commandName'] ?? null;
            if ($job instanceof \App\Jobs\RunsOutsideClinicContext
                || (is_string($job) && is_subclass_of($job, \App\Jobs\RunsOutsideClinicContext::class))) return [];
            $snapshot = TenantContextSnapshot::capture();

            return $snapshot ? ['tenant_context' => $snapshot] : [];
        });

        Queue::before(function (JobProcessing $event): void {
            try { \Illuminate\Support\Facades\Cache::forever('platform.queue_worker_last_seen', now()->toIso8601String()); } catch (\Throwable) {}
            $snapshot = $event->job->payload()['tenant_context'] ?? null;
            app(TenantContext::class)->clear();
            TenantContextSnapshot::forgetRestored();

            if (is_array($snapshot)) {
                TenantContextSnapshot::restore($snapshot);
                if (($event->job->payload()['displayName'] ?? '') !== \App\Mail\SubscriptionBillingMail::class) {
                    app(\App\Services\ClinicAccessService::class)->assertWritable();
                }
            }
        });

        // A running worker checks in (at most every 30s, also while idle) so messages are only
        // queued when something will actually send them.
        Queue::looping(function (): void {
            static $last = 0;
            if (time() - $last < 30) return;
            $last = time();
            try { \Illuminate\Support\Facades\Cache::put(\App\Services\Messaging\MessageDispatcher::WORKER_HEARTBEAT, $last, 300); } catch (\Throwable) {}
        });

        // Every clinic sends through the platform's Resend account (config/mail.php), so
        // there is no per-clinic mail setup to swap in and out around jobs.
        $clearTenant = fn () => app(TenantContext::class)->clear();
        Queue::after(fn (JobProcessed $event) => $clearTenant());
        Queue::exceptionOccurred(fn (JobExceptionOccurred $event) => $clearTenant());

        // @access('permission', ...) ... @endaccess in views: any one permission is enough.
        Blade::if('access', fn (string ...$permissions) => \App\Support\Access\Access::can(...$permissions));

        // Livewire's own requests from a page are checked against that page's access too.
        \Livewire\Livewire::addPersistentMiddleware([
            \App\Http\Middleware\EnsureOpticalAccess::class,
            \App\Http\Middleware\EnsureScreenAccess::class,
        ]);

        // @feature('feature_name') ... @else ... @endfeature
        Blade::if('feature', fn(string $f) => LicenseService::has($f));

        // Global Date Directive
        Blade::directive('formatDate', function ($expression) {
            return "<?php echo {$expression} 
                ? htmlspecialchars_decode(\\Carbon\\Carbon::parse({$expression})->format('jS F, Y')) 
                : ''; 
            ?>";
        });

        // Share settings safely
        if (!app()->runningInConsole() && Schema::hasTable('settings')) {
            $settings = \App\Models\Setting::first() ?? new \App\Models\Setting([
                'clinic_name' => 'Eye Clinic System',
                'clinic_address' => '',
                'clinic_logo' => null
            ]);

            view()->share('appSettings', $settings);
        }

        // Super Admin Gate
        Gate::before(function ($user, $ability) {
            return $user->hasRole('Super Admin') ? true : null;
        });
    }

    /**
     * whereDateIndexed() / orWhereDateIndexed(): the same filter as whereDate(), written as a
     * range on the raw column (`col >= day AND col < next day`) instead of `DATE(col) = day`.
     * Wrapping the column in DATE() stops MySQL using its index, so "today's sales" would
     * otherwise scan the branch's whole history. Works for DATE and DATETIME columns.
     */
    private function registerIndexedDateFilters(): void
    {
        \Illuminate\Database\Query\Builder::macro('whereDateIndexed', function ($column, $operator, $value = null, $boolean = 'and') {
            /** @var \Illuminate\Database\Query\Builder $this */
            [$value, $operator] = func_num_args() === 2 ? [$operator, '='] : [$value, $operator];
            if ($value === null) {
                return $this->whereDate($column, $operator, $value, $boolean);
            }

            $day = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : \Carbon\Carbon::parse($value)->toDateString();
            $next = \Carbon\Carbon::parse($day)->addDay()->toDateString();

            return $this->where(function ($query) use ($column, $operator, $day, $next) {
                match ($operator) {
                    '=' => $query->where($column, '>=', $day)->where($column, '<', $next),
                    '>=' => $query->where($column, '>=', $day),
                    '>' => $query->where($column, '>=', $next),
                    '<' => $query->where($column, '<', $day),
                    '<=' => $query->where($column, '<', $next),
                    '!=', '<>' => $query->where($column, '<', $day)->orWhere($column, '>=', $next),
                    default => throw new \InvalidArgumentException("Unsupported date operator [{$operator}]."),
                };
            }, null, null, $boolean);
        });

        \Illuminate\Database\Query\Builder::macro('orWhereDateIndexed', function ($column, $operator, $value = null) {
            /** @var \Illuminate\Database\Query\Builder $this */
            [$value, $operator] = func_num_args() === 2 ? [$operator, '='] : [$value, $operator];

            return $this->whereDateIndexed($column, $operator, $value, 'or');
        });
    }
}
