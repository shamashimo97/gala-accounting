<?php

use App\Http\Controllers\AccountantQuestionController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BackfillController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompletenessController;
use App\Http\Controllers\ConversionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\TodayController;
use App\Http\Controllers\DiscrepancyController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EInvoicingController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseSheetController;
use App\Http\Controllers\FeeAgreementController;
use App\Http\Controllers\FinancialStatementController;
use App\Http\Controllers\HostawayWebhookController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LandlordController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\ListingController;
use App\Http\Controllers\McpActivityController;
use App\Http\Controllers\OwnerExpenseController;
use App\Http\Controllers\PayoutController;
use App\Http\Controllers\PeriodLockController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PropertyStatementController;
use App\Http\Controllers\ReconcileController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SignUpController;
use App\Http\Controllers\StatementController;
use App\Http\Controllers\StyleguideController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VatController;
use App\Http\Controllers\ViewAsController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

// Login, password reset and 2FA routes are registered by Fortify. Sign-up creates a pending account the owner must approve.

Route::middleware(['guest', 'throttle:20,1'])->group(function () {
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.accept');
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->name('invitations.accept.store');
    Route::get('/sign-up', [SignUpController::class, 'show'])->name('sign-up');
});
Route::post('/sign-up', [SignUpController::class, 'store'])->middleware(['guest', 'throttle:5,1'])->name('sign-up.store');

Route::middleware(['auth', 'active', 'view-as'])->group(function () {
    Route::post('/view-as/exit', [ViewAsController::class, 'exit'])->name('view-as.exit');
    Route::get('/security', SecurityController::class)->name('security');

    // Everything below requires confirmed 2FA for any role that can write.
    Route::middleware('2fa.enforced')->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::get('/today', TodayController::class)->name('today');
        Route::get('/guide', GuideController::class)->name('guide');

        Route::middleware('can:manage-users')->group(function () {
            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
            Route::post('/users/{user}/approve', [UserController::class, 'approve'])->name('users.approve');
            Route::post('/users/{user}/reject', [UserController::class, 'reject'])->name('users.reject');
            Route::post('/users/{user}/reset-link', [UserController::class, 'resetLink'])->name('users.reset-link');
            Route::post('/users/{user}/view-as', [ViewAsController::class, 'start'])->name('view-as.start');
            Route::post('/invitations', [InvitationController::class, 'store'])->name('invitations.store');
            Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
        });

        // Master data: everyone can read; writers per gate.
        Route::get('/landlords', [LandlordController::class, 'index'])->name('landlords.index');
        Route::get('/properties', [PropertyController::class, 'index'])->name('properties.index');
        Route::get('/properties/ids.csv', [PropertyController::class, 'exportIds'])->name('properties.export-ids');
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
        // Reconciliation, statement imports and the audit pack
        Route::get('/reconciliation', [ReconciliationController::class, 'index'])->name('reconciliation.index');
        Route::get('/reconciliation/payouts', [ReconciliationController::class, 'payouts'])->name('reconciliation.payouts');
        Route::get('/reconciliation/imports/{import}', [ReconciliationController::class, 'showImport'])->name('reconciliation.imports.show');
        Route::post('/reconciliation/run', [ReconciliationController::class, 'run'])->name('reconciliation.run')->middleware('can:run-reconciliation');
        Route::middleware('can:import-statements')->group(function () {
            Route::post('/reconciliation/imports/channel', [ReconciliationController::class, 'importChannel'])->name('reconciliation.imports.channel');
            Route::post('/reconciliation/imports/bank', [ReconciliationController::class, 'importBank'])->name('reconciliation.imports.bank');
        });
        Route::post('/reconciliation/imports/{import}/record', [ReconciliationController::class, 'record'])->name('reconciliation.imports.record')->middleware('can:record-payouts');
        Route::middleware('can:export-audit-pack')->group(function () {
            Route::get('/audit-pack', [ReconciliationController::class, 'auditPackForm'])->name('audit-pack.form');
            Route::post('/audit-pack', [ReconciliationController::class, 'auditPack'])->name('audit-pack.export');
        });
        // Bank: cycles, statement uploads, matching, expected payouts and reports
        Route::prefix('/bank')->name('bank.')->group(function () {
            Route::get('/', [BankController::class, 'index'])->name('index');
            Route::get('/cycles/{cycle}', [BankController::class, 'cycle'])->name('cycles.show');
            Route::get('/accounts', [BankController::class, 'accounts'])->name('accounts');
            Route::get('/accounts/{account}/statement.{format}', [BankController::class, 'statement'])->name('statement')->whereIn('format', ['pdf', 'xlsx']);
            Route::get('/upload', [BankController::class, 'upload'])->name('upload');
            Route::get('/imports/{import}', [BankController::class, 'showImport'])->name('imports.show');
            Route::get('/imports/{import}/file', [BankController::class, 'file'])->name('imports.file');
            Route::get('/review', [BankController::class, 'review'])->name('review');
            Route::get('/expected', [BankController::class, 'expected'])->name('expected');
            Route::get('/missing', [BankController::class, 'missing'])->name('missing');
            Route::get('/variances', [BankController::class, 'variances'])->name('variances');
            Route::get('/rules', [BankController::class, 'rules'])->name('rules');
            Route::get('/reports', [BankController::class, 'reportsIndex'])->name('reports');
            Route::get('/reports/{report}/export', [BankController::class, 'export'])->name('reports.export');

            Route::middleware('can:manage-bank')->group(function () {
                Route::post('/accounts', [BankController::class, 'storeAccount'])->name('accounts.store');
                Route::put('/accounts/{account}', [BankController::class, 'updateAccount'])->name('accounts.update');
                Route::post('/upload', [BankController::class, 'preview'])->name('upload.preview');
                Route::post('/imports/{import}/remap', [BankController::class, 'remap'])->name('imports.remap');
                Route::post('/imports/{import}/confirm', [BankController::class, 'confirmImport'])->name('imports.confirm');
                Route::post('/imports/{import}/discard', [BankController::class, 'discardImport'])->name('imports.discard');
                Route::post('/cycles/{cycle}/lock', [BankController::class, 'lock'])->name('cycles.lock');
                Route::post('/cycles/{cycle}/no-movement', [BankController::class, 'noMovement'])->name('cycles.no-movement');
                Route::post('/cycles/{cycle}/closing', [BankController::class, 'closing'])->name('cycles.closing');
                Route::post('/lines/confirm', [BankController::class, 'confirmMany'])->name('lines.confirm-many');
                Route::post('/lines/suggest', [BankController::class, 'suggest'])->name('lines.suggest');
                Route::post('/lines/{line}/confirm', [BankController::class, 'confirmLine'])->name('lines.confirm');
                Route::post('/lines/{line}/unmatch', [BankController::class, 'unmatch'])->name('lines.unmatch');
                Route::post('/lines/{line}/expect', [BankController::class, 'expectFromLine'])->name('lines.expect');
                Route::post('/lines/{line}/allocate', [BankController::class, 'allocate'])->name('lines.allocate');
                Route::post('/lines/allocate-confident', [BankController::class, 'allocateConfident'])->name('lines.allocate-confident');
                Route::post('/expected', [BankController::class, 'storeExpected'])->name('expected.store');
                Route::post('/expected/{movement}/write-off', [BankController::class, 'writeOff'])->name('expected.write-off');
                Route::post('/expected/{movement}/by-hand', [BankController::class, 'settleByHand'])->name('expected.by-hand');
                Route::post('/accounts/{account}/records', [BankController::class, 'recordByHand'])->name('accounts.records');
                Route::post('/rules', [BankController::class, 'storeRule'])->name('rules.store');
                Route::post('/rules/{rule}/toggle', [BankController::class, 'toggleRule'])->name('rules.toggle');
            });
            // [RULE] Unlocking a bank cycle is the Owner's alone.
            Route::post('/cycles/{cycle}/unlock', [BankController::class, 'unlock'])->name('cycles.unlock')->middleware('can:unlock-bank-cycles');
        });
        Route::put('/channels/{channel}', [ChannelController::class, 'update'])->name('channels.update')->middleware('can:manage-fee-agreements');
        Route::middleware('can:manage-fee-agreements')->group(function () {
            Route::post('/channels/agents', [ChannelController::class, 'storeAgent'])->name('channels.agents.store');
            Route::post('/channels/{channel}/agreement', [ChannelController::class, 'storeAgreement'])->name('channels.agreement');
            Route::put('/reservations/{reservation}/channel', [ChannelController::class, 'assign'])->name('reservations.channel');
        });

        // VAT
        Route::get('/vat', [VatController::class, 'index'])->name('vat.index');
        Route::get('/vat/gala/{period}', [VatController::class, 'gala'])->name('vat.gala')->where('period', '\d{4}-Q[1-4]');
        Route::get('/vat/gala/{period}/export', [VatController::class, 'export'])->name('vat.gala.export')->where('period', '\d{4}-Q[1-4]');
        Route::get('/vat/gala/{period}/box/{box}', [VatController::class, 'box'])->name('vat.gala.box')->where('period', '\d{4}-Q[1-4]');
        Route::get('/vat/gala/{period}/file', [VatController::class, 'assistant'])->name('vat.gala.file')->where('period', '\d{4}-Q[1-4]')->middleware('can:manage-vat');
        Route::prefix('/vat/landlords/{landlord}/{period}')->where(['period' => '\d{4}-(Q[1-4]|\d{2})'])->group(function () {
            Route::get('/', [VatController::class, 'landlord'])->name('vat.landlord');
            Route::get('/export', [VatController::class, 'landlordExport'])->name('vat.landlord.export');
            Route::get('/box/{box}', [VatController::class, 'landlordBox'])->name('vat.landlord.box');
            Route::middleware('can:manage-vat')->group(function () {
                Route::get('/file', [VatController::class, 'landlordAssistant'])->name('vat.landlord.file');
                Route::get('/pack', [VatController::class, 'landlordPack'])->name('vat.landlord.pack');
                Route::post('/pack/send', [VatController::class, 'sendLandlordPack'])->name('vat.landlord.pack.send');
            });
        });
        Route::get('/vat/returns/{return}/download/{kind}', [VatController::class, 'download'])->name('vat.returns.download');
        Route::middleware('can:manage-vat')->group(function () {
            Route::post('/vat/returns/{return}/adjustments', [VatController::class, 'storeAdjustment'])->name('vat.adjustments.store');
            Route::post('/vat/returns/{return}/confirm-boxes', [VatController::class, 'confirmBoxes'])->name('vat.returns.confirm');
            Route::post('/vat/returns/{return}/notes', [VatController::class, 'storeNote'])->name('vat.returns.notes');
            Route::delete('/vat/adjustments/{adjustment}', [VatController::class, 'destroyAdjustment'])->name('vat.adjustments.destroy');
            Route::post('/vat/returns/{return}/{action}', [VatController::class, 'advance'])->name('vat.returns.advance')->whereIn('action', ['review', 'ready', 'reopen', 'filed', 'paid']);
            Route::post('/vat/faf', [VatController::class, 'faf'])->name('vat.faf');
        });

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
        Route::get('/financials', [FinancialStatementController::class, 'index'])->middleware('can:view-financials')->name('financials.index');
        Route::get('/insights', [InsightsController::class, 'index'])->middleware('can:view-insights')->name('insights.index');
        Route::middleware('can:view-financials')->group(function () {
            Route::get('/einvoicing', [EInvoicingController::class, 'index'])->name('einvoicing.index');
            Route::get('/einvoicing/documents/{document}/xml', [EInvoicingController::class, 'xml'])->name('einvoicing.xml');
        });
        Route::post('/einvoicing/documents/{document}/submit', [EInvoicingController::class, 'submit'])->middleware('can:issue-documents')->name('einvoicing.submit');
        // Company expenses and suppliers
        Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/expenses/recurring', [ExpenseController::class, 'recurring'])->name('expenses.recurring');
        Route::get('/expenses/register', [ExpenseController::class, 'register'])->name('expenses.register');
        Route::middleware('can:manage-expenses')->group(function () {
            Route::get('/suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
            Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
            Route::get('/suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->name('suppliers.edit');
            Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
            Route::get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
            Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
            Route::post('/expenses/recurring', [ExpenseController::class, 'storeRecurring'])->name('expenses.recurring.store');
            Route::post('/expenses/recurring/{rule}/toggle', [ExpenseController::class, 'toggleRecurring'])->name('expenses.recurring.toggle');
            Route::post('/expenses/recurring/{rule}/paid', [ExpenseController::class, 'markRecurringPaid'])->name('expenses.recurring.paid');
            Route::post('/expenses/recurring/{rule}/matching', [ExpenseController::class, 'updateRecurringMatching'])->name('expenses.recurring.matching');
            Route::post('/expenses/recurring/{rule}/from-bank/{line}', [ExpenseController::class, 'bookRecurringFromBank'])->name('expenses.recurring.from-bank');
            Route::post('/expenses/recurring-from-bank', [ExpenseController::class, 'bookAllRecurringFromBank'])->name('expenses.recurring.from-bank-all');
            Route::post('/expenses/recurring-detected', [ExpenseController::class, 'storeDetectedRecurring'])->name('expenses.recurring.detected');
            Route::get('/expenses/{expense}/edit', [ExpenseController::class, 'edit'])->name('expenses.edit');
            Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->name('expenses.update');
            Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
            Route::post('/expenses/{expense}/attach', [ExpenseController::class, 'attach'])->name('expenses.attach');
            Route::post('/expenses/{expense}/post', [ExpenseController::class, 'post'])->name('expenses.post');
            Route::post('/expenses/{expense}/pay', [ExpenseController::class, 'pay'])->name('expenses.pay');
            Route::post('/expenses/{expense}/reverse', [ExpenseController::class, 'reverse'])->name('expenses.reverse');
            Route::post('/expenses/{expense}/vat-claim', [ExpenseController::class, 'changeClaim'])->name('expenses.vat-claim');
            Route::post('/expenses/{expense}/register-details', [ExpenseController::class, 'updateRegisterDetails'])->name('expenses.register-details');
        });
        Route::get('/expenses/{expense}', [ExpenseController::class, 'show'])->name('expenses.show');

        // Reconciliations: Tourism Dirham against DTCM, owner payouts on the 15th–14th cycle, cleaning per reservation
        Route::get('/reconcile/tourism-dirham', [ReconcileController::class, 'tourismDirham'])->name('reconcile.tourism-dirham');
        Route::get('/reconcile/owner-payouts', [ReconcileController::class, 'ownerPayouts'])->name('reconcile.owner-payouts');
        Route::get('/reconcile/owner-payouts/{landlord}', [ReconcileController::class, 'ownerPayoutsLandlord'])->name('reconcile.owner-payouts.landlord');
        Route::get('/reconcile/cleaning', [ReconcileController::class, 'cleaning'])->name('reconcile.cleaning');
        Route::middleware('can:record-payouts')->group(function () {
            Route::post('/reconcile/tourism-dirham/payments', [ReconcileController::class, 'storeRemittance'])->name('reconcile.tourism-dirham.store');
            Route::post('/reconcile/tourism-dirham/payments/{remittance}/link', [ReconcileController::class, 'linkRemittance'])->name('reconcile.tourism-dirham.link');
            Route::post('/reconcile/tourism-dirham/payments/{remittance}/reverse', [ReconcileController::class, 'reverseRemittance'])->name('reconcile.tourism-dirham.reverse');
            Route::post('/reconcile/cleaning/import', [ReconcileController::class, 'importCleaning'])->name('reconcile.cleaning.import');
            Route::post('/reconcile/cleaning/bank-words', [ReconcileController::class, 'cleaningBankWords'])->name('reconcile.cleaning.bank-words');
            Route::post('/reconcile/cleaning/reservations/{reservation}', [ReconcileController::class, 'storeCleaningCharge'])->name('reconcile.cleaning.store');
            Route::post('/reconcile/cleaning/charges/{charge}/assign', [ReconcileController::class, 'assignCleaningCharge'])->name('reconcile.cleaning.assign');
            Route::post('/reconcile/cleaning/charges/{charge}/void', [ReconcileController::class, 'voidCleaningCharge'])->name('reconcile.cleaning.void');
        });

        // Owner expenses and extras (Hostaway "Expenses & Extras"), allocated to property statements only
        Route::get('/owner-expenses', [OwnerExpenseController::class, 'index'])->name('owner-expenses.index');
        Route::middleware('can:manage-statements')->group(function () {
            Route::post('/owner-expenses/pull', [OwnerExpenseController::class, 'pull'])->name('owner-expenses.pull');
            Route::post('/owner-expenses', [OwnerExpenseController::class, 'store'])->name('owner-expenses.store');
            Route::post('/owner-expenses/{expense}/exclude', [OwnerExpenseController::class, 'exclude'])->name('owner-expenses.exclude');
            Route::post('/owner-expenses/{expense}/assign', [OwnerExpenseController::class, 'assign'])->name('owner-expenses.assign');
            Route::post('/expense-sheets', [ExpenseSheetController::class, 'upload'])->name('expense-sheets.upload');
            Route::get('/expense-sheets/{token}', [ExpenseSheetController::class, 'review'])->name('expense-sheets.review');
            Route::post('/expense-sheets/{token}', [ExpenseSheetController::class, 'apply'])->name('expense-sheets.apply');
        });

        // Owner statements per property (calendar month, pro rata, reconciled against Hostaway)
        Route::get('/property-statements', [PropertyStatementController::class, 'index'])->name('property-statements.index');
        Route::get('/property-statements/{property}/{period}', [PropertyStatementController::class, 'show'])->name('property-statements.show')->where('period', '\d{4}-\d{2}');
        Route::get('/property-statements/{statement}/pdf', [PropertyStatementController::class, 'pdf'])->name('property-statements.pdf');
        Route::middleware('can:manage-statements')->group(function () {
            Route::post('/property-statements/generate', [PropertyStatementController::class, 'generateAll'])->name('property-statements.generate-all');
            Route::post('/property-statements/{property}/{period}/generate', [PropertyStatementController::class, 'generate'])->name('property-statements.generate')->where('period', '\d{4}-\d{2}');
            Route::post('/property-statements/{statement}/finalise', [PropertyStatementController::class, 'finalise'])->name('property-statements.finalise');
            Route::post('/property-statements/{statement}/reopen', [PropertyStatementController::class, 'reopen'])->name('property-statements.reopen');
        });

        // Owner statements
        Route::get('/statements', [StatementController::class, 'index'])->name('statements.index');
        Route::get('/statements/{landlord}/{period}', [StatementController::class, 'show'])->name('statements.show')->where('period', '\d{4}-\d{2}');
        Route::get('/statements/{statement}/pdf', [StatementController::class, 'pdf'])->name('statements.pdf');
        Route::middleware('can:manage-statements')->group(function () {
            Route::post('/statements/{statement}/finalise', [StatementController::class, 'finalise'])->name('statements.finalise');
            Route::post('/statements/{statement}/reopen', [StatementController::class, 'reopen'])->name('statements.reopen');
            Route::post('/statements/{statement}/lock', [StatementController::class, 'lock'])->name('statements.lock');
        });

        // Payouts and bank movements
        Route::get('/payouts', [PayoutController::class, 'index'])->name('payouts.index');
        Route::middleware('can:record-payouts')->group(function () {
            Route::get('/payouts/{landlord}/create', [PayoutController::class, 'create'])->name('payouts.create');
            Route::post('/payouts/{landlord}', [PayoutController::class, 'store'])->name('payouts.store');
            Route::post('/payouts/{payout}/reverse', [PayoutController::class, 'reverse'])->name('payouts.reverse');
            Route::post('/bank/govt-fees', [PayoutController::class, 'remitGovtFees'])->name('bank.govt-fees');
            Route::post('/reservations/{reservation}/channel-payout', [PayoutController::class, 'channelReceipt'])->name('reservations.channel-payout');
        });
        Route::post('/landlord-bank-changes/{change}', [LandlordController::class, 'decideBankChange'])->name('landlords.bank-change')->middleware('can:approve-bank-changes');

        Route::get('/conversions', [ConversionController::class, 'index'])->name('conversions.index');
        Route::get('/conversions/export', [ConversionController::class, 'export'])->name('conversions.export');
        Route::post('/conversions/run', [ConversionController::class, 'run'])->name('conversions.run')->middleware('can:issue-documents');
        Route::get('/styleguide/invoices', [StyleguideController::class, 'invoices'])->name('styleguide.invoices');
        Route::get('/styleguide/invoices/{sample}.pdf', [StyleguideController::class, 'sample'])->name('styleguide.invoices.sample');

        Route::put('/company', [CompanyController::class, 'update'])->name('company.update')->middleware('can:manage-company');

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update')->middleware('can:manage-settings');

        Route::get('/accountant-questions', [AccountantQuestionController::class, 'index'])->name('accountant-questions.index');
        Route::post('/accountant-questions/{key}', [AccountantQuestionController::class, 'answer'])->name('accountant-questions.answer')
            ->middleware('can:answer-accountant-questions')->where('key', '[a-z_]+');

        Route::get('/period-locks', [PeriodLockController::class, 'index'])->name('period-locks.index');
        Route::post('/period-locks', [PeriodLockController::class, 'store'])->name('period-locks.store')->middleware('can:lock-periods');
        Route::post('/period-locks/{periodLock}/unlock', [PeriodLockController::class, 'unlock'])->name('period-locks.unlock')->middleware('can:unlock-periods');

        Route::get('/audit-log', AuditLogController::class)->name('audit-log.index')->middleware('can:view-audit-log');

        // Phase 8: MCP tokens (Owner) and the MCP activity log. Neither is reachable through the MCP itself.
        Route::middleware('can:manage-settings')->group(function () {
            Route::get('/api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
            Route::post('/api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
            Route::post('/api-tokens/{apiToken}/revoke', [ApiTokenController::class, 'revoke'])->name('api-tokens.revoke');

            // Phase 9: the backfill from 2026-10-01.
            Route::get('/backfill', [BackfillController::class, 'index'])->name('backfill.index');
            Route::get('/backfill/runs/{run}', [BackfillController::class, 'show'])->name('backfill.show');
            Route::post('/backfill/dry-run', [BackfillController::class, 'dryRun'])->name('backfill.dry-run');
            Route::post('/backfill/commit', [BackfillController::class, 'commit'])->name('backfill.commit');
        });
        Route::get('/mcp-activity', McpActivityController::class)->name('mcp-activity.index')->middleware('can:view-audit-log');
    });
});

// Called by Hostaway, not by a browser: HTTP basic auth, no session, no CSRF token.
Route::post('/webhooks/hostaway', HostawayWebhookController::class)->name('webhooks.hostaway')->withoutMiddleware([ValidateCsrfToken::class, PreventRequestForgery::class])->middleware('throttle:120,1');
