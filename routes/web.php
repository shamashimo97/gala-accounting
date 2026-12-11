<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\PeriodLockController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Login, password reset and 2FA routes are registered by Fortify. There is no public sign-up.

Route::middleware(['guest', 'throttle:20,1'])->group(function () {
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.accept');
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->name('invitations.accept.store');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/security', SecurityController::class)->name('security');

    // Everything below requires confirmed 2FA for any role that can write.
    Route::middleware('2fa.enforced')->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        Route::middleware('can:manage-users')->group(function () {
            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
            Route::post('/invitations', [InvitationController::class, 'store'])->name('invitations.store');
            Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
        });

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update')->middleware('can:manage-settings');

        Route::get('/period-locks', [PeriodLockController::class, 'index'])->name('period-locks.index');
        Route::post('/period-locks', [PeriodLockController::class, 'store'])->name('period-locks.store')->middleware('can:lock-periods');
        Route::post('/period-locks/{periodLock}/unlock', [PeriodLockController::class, 'unlock'])->name('period-locks.unlock')->middleware('can:unlock-periods');

        Route::get('/audit-log', AuditLogController::class)->name('audit-log.index')->middleware('can:view-audit-log');
    });
});
