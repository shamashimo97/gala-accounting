<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompletenessController;
use App\Http\Controllers\ConversionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiscrepancyController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FeeAgreementController;
use App\Http\Controllers\HostawayWebhookController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LandlordController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\ListingController;
use App\Http\Controllers\PeriodLockController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StyleguideController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\UserController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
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

        // Master data: everyone can read; writers per gate.
        Route::get('/landlords', [LandlordController::class, 'index'])->name('landlords.index');
        Route::get('/properties', [PropertyController::class, 'index'])->name('properties.index');
        Route::get('/listings', [ListingController::class, 'index'])->name('listings.index');
        Route::get('/channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::get('/completeness', [CompletenessController::class, 'index'])->name('completeness.index');
        Route::get('/completeness/export', [CompletenessController::class, 'export'])->name('completeness.export');
        Route::get('/attachments/{attachment}', [AttachmentController::class, 'download'])->name('attachments.download');
        Route::get('/company', [CompanyController::class, 'edit'])->name('company.edit');

        Route::middleware('can:manage-masterdata')->group(function () {
            Route::get('/landlords/create', [LandlordController::class, 'create'])->name('landlords.create');
            Route::post('/landlords', [LandlordController::class, 'store'])->name('landlords.store');
            Route::get('/landlords/{landlord}/edit', [LandlordController::class, 'edit'])->name('landlords.edit');
            Route::put('/landlords/{landlord}', [LandlordController::class, 'update'])->name('landlords.update');

            Route::get('/properties/create', [PropertyController::class, 'create'])->name('properties.create');
            Route::post('/properties', [PropertyController::class, 'store'])->name('properties.store');
            Route::get('/properties/{property}/edit', [PropertyController::class, 'edit'])->name('properties.edit');
            Route::put('/properties/{property}', [PropertyController::class, 'update'])->name('properties.update');
            Route::post('/properties/{property}/status', [PropertyController::class, 'status'])->name('properties.status');

            Route::post('/listings', [ListingController::class, 'store'])->name('listings.store');
            Route::post('/listings/{listing}/map', [ListingController::class, 'map'])->name('listings.map');
            Route::post('/listings/{listing}/unmap', [ListingController::class, 'unmap'])->name('listings.unmap');
            Route::post('/listings/{listing}/internal-only', [ListingController::class, 'internalOnly'])->name('listings.internal-only');

            Route::post('/attachments/{targetType}/{targetId}', [AttachmentController::class, 'store'])->name('attachments.store')->whereNumber('targetId');
            Route::post('/attachments/{attachment}/archive', [AttachmentController::class, 'archive'])->name('attachments.archive');

            Route::get('/import', [ImportController::class, 'show'])->name('import.show');
            Route::get('/import/template', [ImportController::class, 'template'])->name('import.template');
            Route::post('/import/preview', [ImportController::class, 'preview'])->name('import.preview');
            Route::post('/import/commit', [ImportController::class, 'commit'])->name('import.commit');
        });

        Route::get('/landlords/{landlord}', [LandlordController::class, 'show'])->name('landlords.show');
        Route::get('/properties/{property}', [PropertyController::class, 'show'])->name('properties.show');

        Route::middleware('can:manage-fee-agreements')->group(function () {
            Route::post('/properties/{property}/fee-agreements', [FeeAgreementController::class, 'store'])->name('fee-agreements.store');
            Route::post('/fee-agreements/{feeAgreement}/confirm', [FeeAgreementController::class, 'confirm'])->name('fee-agreements.confirm');
            Route::post('/channel-mappings', [ChannelController::class, 'storeMapping'])->name('channel-mappings.store');
            Route::delete('/channel-mappings/{mapping}', [ChannelController::class, 'destroyMapping'])->name('channel-mappings.destroy');
        });

        // Hostaway sync, reservations and discrepancies
        Route::get('/reservations', [ReservationController::class, 'index'])->name('reservations.index');
        Route::get('/reservations/{reservation}', [ReservationController::class, 'show'])->name('reservations.show');
        Route::get('/reservations/{reservation}/snapshots/{snapshot}', [ReservationController::class, 'snapshot'])->name('reservations.snapshot')->middleware('can:view-raw-snapshots');
        Route::post('/reservations/{reservation}/sync', [ReservationController::class, 'sync'])->name('reservations.sync')->middleware('can:run-sync');
        Route::get('/sync', [SyncController::class, 'index'])->name('sync.index');
        Route::post('/sync', [SyncController::class, 'store'])->name('sync.store')->middleware('can:run-sync');
        Route::post('/finance-field-mappings', [SyncController::class, 'storeMapping'])->name('finance-field-mappings.store')->middleware('can:resolve-discrepancies');
        Route::get('/discrepancies', [DiscrepancyController::class, 'index'])->name('discrepancies.index');
        Route::put('/discrepancies/{discrepancy}', [DiscrepancyController::class, 'update'])->name('discrepancies.update')->middleware('can:resolve-discrepancies');

        // Invoice engine: pro formas, tax invoices, credit notes, conversion calendar
        Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
        Route::get('/documents/export', [DocumentController::class, 'export'])->name('documents.export');
        Route::get('/documents/{document}', [DocumentController::class, 'show'])->name('documents.show');
        Route::get('/documents/{document}/pdf', [DocumentController::class, 'pdf'])->name('documents.pdf');
        Route::get('/documents/{document}/json', [DocumentController::class, 'json'])->name('documents.json');
        Route::post('/reservations/{reservation}/pro-forma', [DocumentController::class, 'refreshProForma'])->name('reservations.pro-forma')->middleware('can:write');
        Route::post('/reservations/{reservation}/credit', [DocumentController::class, 'credit'])->name('reservations.credit')->middleware('can:issue-documents');
        Route::get('/ledger', [LedgerController::class, 'index'])->name('ledger.index');
        Route::get('/ledger/journals', [LedgerController::class, 'journals'])->name('ledger.journals');
        Route::middleware('can:post-journals')->group(function () {
            Route::get('/ledger/journals/create', [LedgerController::class, 'create'])->name('ledger.create');
            Route::post('/ledger/journals', [LedgerController::class, 'store'])->name('ledger.store');
        });
        Route::get('/ledger/journals/{entry}', [LedgerController::class, 'entry'])->name('ledger.entry');
        Route::get('/ledger/trial-balance', [LedgerController::class, 'trialBalance'])->name('ledger.trial-balance');
        Route::get('/ledger/accounts/{account}', [LedgerController::class, 'account'])->name('ledger.account');
        Route::get('/ledger/landlords/{landlord}', [LedgerController::class, 'landlord'])->name('ledger.landlord');
        Route::get('/conversions', [ConversionController::class, 'index'])->name('conversions.index');
        Route::get('/conversions/export', [ConversionController::class, 'export'])->name('conversions.export');
        Route::post('/conversions/run', [ConversionController::class, 'run'])->name('conversions.run')->middleware('can:issue-documents');
        Route::get('/styleguide/invoices', [StyleguideController::class, 'invoices'])->name('styleguide.invoices');
        Route::get('/styleguide/invoices/{sample}.pdf', [StyleguideController::class, 'sample'])->name('styleguide.invoices.sample');

        Route::put('/company', [CompanyController::class, 'update'])->name('company.update')->middleware('can:manage-company');

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update')->middleware('can:manage-settings');

        Route::get('/period-locks', [PeriodLockController::class, 'index'])->name('period-locks.index');
        Route::post('/period-locks', [PeriodLockController::class, 'store'])->name('period-locks.store')->middleware('can:lock-periods');
        Route::post('/period-locks/{periodLock}/unlock', [PeriodLockController::class, 'unlock'])->name('period-locks.unlock')->middleware('can:unlock-periods');

        Route::get('/audit-log', AuditLogController::class)->name('audit-log.index')->middleware('can:view-audit-log');
    });
});

// Called by Hostaway, not by a browser: HTTP basic auth, no session, no CSRF token.
Route::post('/webhooks/hostaway', HostawayWebhookController::class)->name('webhooks.hostaway')->withoutMiddleware([ValidateCsrfToken::class, PreventRequestForgery::class])->middleware('throttle:120,1');
