<?php

namespace App\Providers;

use App\Enums\Role;
use App\Events\ReservationImported;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Documents\ReservationChangeHandler;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Support\AuditContext;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Mail;
use App\Mail\Transport\ResendApiTransport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AuditContext::class);
        $this->app->scoped(Settings::class);
        $this->app->singleton(PeriodLocks::class);
    }

    public function boot(): void
    {
        Mail::extend('resend-api', fn () => new ResendApiTransport(config('services.resend.key')));

        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers());

        Gate::define('write', fn (User $user) => $user->role->canWrite());
        Gate::define('manage-masterdata', fn (User $user) => $user->role->canWrite());
        Gate::define('manage-fee-agreements', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('manage-company', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('run-sync', fn (User $user) => $user->role->canWrite());
        Gate::define('resolve-discrepancies', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('view-raw-snapshots', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        foreach (['manage-expenses', 'manage-statements', 'record-payouts', 'approve-bank-changes'] as $ability) {
            Gate::define($ability, fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        }
        foreach (['run-reconciliation', 'import-statements', 'export-audit-pack', 'manage-vat'] as $ability) {
            Gate::define($ability, fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        }
        Gate::define('manage-bank', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('unlock-bank-cycles', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('override-payouts', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('post-journals', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('issue-documents', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('view-financials', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant, Role::ReadOnly));
        Gate::define('view-insights', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('manage-users', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('manage-settings', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('answer-accountant-questions', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('lock-periods', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant));
        Gate::define('unlock-periods', fn (User $user) => $user->hasRole(Role::SuperAdmin));
        Gate::define('view-audit-log', fn (User $user) => $user->hasRole(Role::SuperAdmin, Role::Accountant, Role::ReadOnly));

        Event::listen(ReservationImported::class, ReservationChangeHandler::class);
        Event::listen(Login::class, fn (Login $e) => AuditLog::record('auth.login', $e->user, userId: $e->user->getAuthIdentifier()));
        Event::listen(Logout::class, fn (Logout $e) => $e->user && AuditLog::record('auth.logout', $e->user, userId: $e->user->getAuthIdentifier()));
        Event::listen(PasswordReset::class, fn (PasswordReset $e) => AuditLog::record('auth.password_reset', $e->user, userId: $e->user->getAuthIdentifier()));
        Event::listen(Failed::class, fn (Failed $e) => AuditLog::record(
            'auth.login_failed',
            $e->user,
            meta: ['email' => $e->credentials['email'] ?? null],
            userId: $e->user?->getAuthIdentifier(),
        ));

        // @dubai($timestamp, 'd M Y H:i') renders a UTC timestamp in Dubai time.
        Blade::directive('dubai', fn (string $expression) => "<?php echo e(\\App\\Support\\Dubai::format({$expression})); ?>");
    }
}
