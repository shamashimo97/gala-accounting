<?php

namespace App\Mcp\Tools;

use App\Enums\DocumentType;
use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\FeeAgreement;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\McpActivity;
use App\Models\PeriodLock;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\SyncRun;
use App\Services\AccountantQuestions;
use App\Services\Bank\BankCycles;
use App\Services\CompanyProfile;
use App\Services\Digest\DailyDigest;
use App\Services\MasterData\MasterDataCompleteness;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Services\Vat\VatMonitor;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

final class SystemTools
{
    /** Jobs run_job may start: checks and catch-ups that issue nothing. Conversion has its own two-step tool. */
    public const JOBS = [
        'documents:proformas' => 'Bring pro formas in line with synced bookings',
        'documents:verify' => 'Check serial sequences, hash chains and stored PDFs',
        'ledger:verify' => 'Every journal balances, both books balance, every mirror holds',
        'ledger:post' => 'Post journals that are missing (safe to run twice)',
        'expenses:recurring' => 'Draft expenses for recurring bills that fell due',
        'digest:send' => 'Email the daily digest to the Owner and the accountants now',
    ];

    /** @return list<Tool> */
    public static function tools(): array
    {
        return [
            Tool::make('whoami', 'The token, its scopes, and the user it acts as, with that user\'s role.')
                ->handle(fn (array $a, Call $call) => Result::ok([
                    'user' => ['id' => $call->user->id, 'name' => $call->user->name, 'role' => $call->user->role->value],
                    'token' => ['id' => $call->token->id, 'name' => $call->token->name, 'scopes' => $call->token->scopes, 'expires_at' => $call->token->expires_at],
                    'today_dubai' => Dubai::today()->toDateString(),
                ], "{$call->user->name} ({$call->user->role->label()}) via token \"{$call->token->name}\".")),

            Tool::make('today_summary', 'The Today page: counts that need attention, VAT and bank reminders, last sync.')
                ->covers('DashboardController')
                ->handle(function () {
                    $data = [
                        'landlords' => Landlord::count(),
                        'properties' => Property::count(),
                        'unmapped_listings' => HostawayListing::unmapped()->count(),
                        'properties_blocked_for_invoicing' => app(MasterDataCompleteness::class)->report()->where('blocking', '>', 0)->count(),
                        'open_discrepancies' => Discrepancy::active()->count(),
                        'reservations' => Reservation::count(),
                        'pro_formas_due_to_convert' => Document::currentProForma()->where('type', DocumentType::ProFormaGuest)->whereDate('conversion_due_date', '<=', Dubai::today()->toDateString())->count(),
                        'tax_invoices' => Document::tax()->count(),
                        'unconfirmed_fee_agreements' => FeeAgreement::whereNull('confirmed_at')->count(),
                        'last_sync' => SyncRun::where('status', 'completed')->where('scope', 'window')->latest('id')->first(),
                        'latest_locked_month' => PeriodLock::active()->where('entity_type', PeriodLock::ENTITY_GALA)->max('period'),
                        'vat_reminders' => app(VatMonitor::class)->reminders(),
                        'vat_threshold_alerts' => app(VatMonitor::class)->thresholdAlerts(),
                        'bank_cycles_due' => app(BankCycles::class)->due(),
                    ];

                    return Result::ok($data, "{$data['open_discrepancies']} open discrepancies, {$data['pro_formas_due_to_convert']} pro formas due, {$data['unmapped_listings']} unmapped listings.");
                }),

            Tool::make('global_search', 'Find landlords, properties, reservations and documents by name, code, serial, guest or Hostaway id.')
                ->args(['query!' => S::string('What to look for', 100)])
                ->handle(function (array $a) {
                    $q = trim($a['query']);
                    $like = "%{$q}%";
                    $data = [
                        'landlords' => Landlord::where('legal_name', 'like', $like)->orWhere('code', 'like', $like)->limit(10)->get(['id', 'code', 'legal_name']),
                        'properties' => Property::where('official_name', 'like', $like)->orWhere('unit_no', 'like', $like)->orWhere('building', 'like', $like)->limit(10)->get(['id', 'landlord_id', 'official_name', 'building', 'unit_no']),
                        'reservations' => Reservation::where('guest_name', 'like', $like)->orWhere('channel_confirmation_code', 'like', $like)
                            ->orWhere('hostaway_reservation_id', ctype_digit($q) ? (int) $q : -1)->limit(10)->get(['id', 'hostaway_reservation_id', 'guest_name', 'check_in', 'check_out', 'status']),
                        'documents' => Document::where('serial', 'like', $like)->orWhere('master_serial', 'like', $like)->limit(10)->get(['id', 'type', 'serial', 'master_serial', 'issue_date', 'gross', 'status']),
                    ];
                    $n = array_sum(array_map('count', $data));

                    return Result::ok($data, "{$n} match(es) for \"{$q}\".");
                }),

            Tool::make('get_settings', 'Every setting (compliance switches included) with its current value, allowed values and help text.')
                ->covers('SettingsController@index')
                ->handle(function () {
                    $settings = app(Settings::class);
                    $data = collect($settings->definitions())->map(fn ($d, $key) => ['value' => $settings->get($key)] + array_intersect_key($d, array_flip(['label', 'help', 'type', 'options', 'min', 'max', 'default'])))->all();

                    return Result::ok($data, count($data).' settings.');
                }),

            Tool::make('update_settings', 'Change settings, all or none. Compliance switches change how documents are taxed or numbered: they are logged prominently.')
                ->scope('admin')->can('manage-settings')->confirm()->covers('SettingsController@update')
                ->args(['values!' => S::object([], 'Setting key => new value, e.g. {"conversion_offset_days": 14}', open: true)])
                ->handle(function (array $a) {
                    $changes = app(Settings::class)->saveMany($a['values']);
                    if ($changes !== []) {
                        AuditLog::record('settings.changed_via_mcp', meta: ['changes' => $changes]);
                    }

                    return Result::ok(['changed' => $changes], $changes === [] ? 'Nothing changed.' : 'Changed: '.implode(', ', array_keys($changes)).'.');
                }),

            Tool::make('list_accountant_questions', 'Open tax questions for the accountant, with their options, the current setting and any answer given.')
                ->covers('AccountantQuestionController@index')
                ->handle(function () {
                    $questions = app(AccountantQuestions::class);
                    $data = collect($questions->all())->map(fn ($q) => array_diff_key($q, ['target' => true]))->all();

                    return Result::ok($data, $questions->openCount().' open question(s).');
                }),

            Tool::make('answer_accountant_question', 'Record the accountant\'s answer to a tax question. The answer is applied at once (it sets the matching setting or channel treatment).')
                ->scope('admin')->can('answer-accountant-questions')->confirm()->covers('AccountantQuestionController@answer')
                ->args(['key!' => S::string('Question key from list_accountant_questions', 60), 'answer!' => S::string('One of the question\'s option keys', 60), 'note' => S::string('', 2000)])
                ->handle(fn (array $a, Call $call) => Result::ok(app(AccountantQuestions::class)->answer($a['key'], $a['answer'], $a['note'] ?? null, $call->user), 'Answer saved and applied.')),

            Tool::make('get_company', 'Gala Guests\' company profile as printed on fee invoices (IBAN shown by its last 4 characters).')
                ->covers('CompanyController@edit')
                ->handle(fn () => Result::ok(Company::current(), 'Company profile.')),

            Tool::make('update_company', 'Update Gala Guests\' company profile. Omitted fields keep their value.')
                ->scope('admin')->can('manage-company')->covers('CompanyController@update')
                ->args([
                    'legal_name' => S::string('', 255), 'trade_licence_no' => S::string('', 100), 'trn' => S::string('15 digits', 15),
                    'address' => S::string('', 1000), 'email' => S::string('', 255), 'phone' => S::string('', 50), 'bank_name' => S::string('', 255),
                    'bank_account_name' => S::string('', 255), 'bank_iban' => S::string('', 40), 'bank_swift' => S::string('', 11), 'invoice_footer' => S::string('', 2000),
                ])
                ->handle(function (array $a) {
                    $company = Company::current();
                    $current = $company->only(['legal_name', 'trade_licence_no', 'trn', 'address', 'email', 'phone', 'bank_name', 'bank_account_name', 'bank_iban', 'bank_swift', 'invoice_footer']);

                    return Result::ok(app(CompanyProfile::class)->update($a + $current), 'Company profile saved.');
                }),

            Tool::make('list_period_locks', 'Locked and unlocked months, for Gala Guests and for landlords.')
                ->covers('PeriodLockController@index')
                ->handle(fn () => Result::ok(PeriodLock::orderByDesc('period')->orderByDesc('id')->limit(200)->get(), 'Period locks.')),

            Tool::make('lock_period', 'Lock a month of Gala Guests\' ledger (or one landlord\'s). Nothing dated in it can change afterwards. There is no unlock through the MCP.')
                ->scope('admin')->can('lock-periods')->confirm()->covers('PeriodLockController@store')
                ->args(['month!' => S::month(), 'reason' => S::string('', 1000), 'landlord_id' => S::int('Lock one landlord\'s month instead of Gala Guests\'')])
                ->handle(function (array $a, Call $call) {
                    $landlord = isset($a['landlord_id']) ? Landlord::findOrFail($a['landlord_id']) : null;
                    $lock = app(PeriodLocks::class)->lock($a['month'], $call->user, $a['reason'] ?? null,
                        $landlord ? PeriodLock::ENTITY_LANDLORD : PeriodLock::ENTITY_GALA, $landlord?->id);

                    return Result::ok($lock, "{$a['month']} locked for ".($landlord?->code ?? 'Gala Guests').'.');
                }),

            Tool::make('audit_log', 'The audit log, newest first (who, what, before, after, source).')
                ->can('view-audit-log')->covers('AuditLogController')
                ->args(['source' => S::enum(['ui', 'mcp', 'sync', 'scheduler', 'console']), 'event' => S::string('Event name prefix', 60), 'from' => S::date(), 'to' => S::date(), 'limit' => S::int('Up to 200, default 50')])
                ->handle(function (array $a) {
                    $tz = config('gala.timezone');
                    $logs = AuditLog::with('user:id,name')
                        ->when($a['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
                        ->when($a['event'] ?? null, fn ($q, $v) => $q->where('event', 'like', $v.'%'))
                        ->when($a['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', CarbonImmutable::parse($v, $tz)->startOfDay()->utc()))
                        ->when($a['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', CarbonImmutable::parse($v, $tz)->addDay()->startOfDay()->utc()))
                        ->latest('id')->limit(min(200, (int) ($a['limit'] ?? 50)))->get();

                    return Result::ok($logs, $logs->count().' audit entries.');
                }),

            Tool::make('list_mcp_activity', 'Recent MCP calls: token, tool, outcome, one-line summary.')
                ->can('view-audit-log')->covers('McpActivityController')
                ->args(['tool' => S::string('', 80), 'limit' => S::int('Up to 200, default 50')])
                ->handle(function (array $a) {
                    $rows = McpActivity::with('token:id,name')->when($a['tool'] ?? null, fn ($q, $v) => $q->where('tool', $v))
                        ->latest('id')->limit(min(200, (int) ($a['limit'] ?? 50)))->get(['id', 'api_token_id', 'method', 'tool', 'outcome', 'summary', 'duration_ms', 'created_at']);

                    return Result::ok($rows, $rows->count().' MCP calls.');
                }),

            Tool::make('daily_digest', 'This morning\'s digest as data: overnight jobs, what is blocked, discrepancies, bank, VAT deadlines, statements, MCP use. Nothing is sent.')
                ->handle(function () {
                    $digest = app(DailyDigest::class)->build();

                    return Result::ok($digest, $digest['attention'].' area(s) need attention.');
                }),

            Tool::make('scheduler_status', 'The nightly jobs, when they run (Dubai time) and when each runs next.')
                ->handle(function () {
                    $events = collect(app(Schedule::class)->events())->map(fn ($e) => [
                        'command' => trim(preg_replace('/^.*artisan[\'"]?\s+/', '', $e->command ?? (string) $e->description)),
                        'cron' => $e->expression,
                        'timezone' => (string) ($e->timezone ?? config('app.timezone')),
                        'next_run' => CarbonImmutable::instance($e->nextRunDate())->setTimezone(config('gala.timezone'))->toIso8601String(),
                    ])->values();

                    return Result::ok(['jobs' => $events, 'run_job_allows' => self::JOBS], $events->count().' scheduled jobs.');
                }),

            Tool::make('run_job', 'Run one of the safe background jobs now (checks and catch-ups that issue nothing).')
                ->scope('admin')->can('manage-settings')->ownTransactions()
                ->args(['name!' => S::enum(array_keys(self::JOBS))])
                ->handle(function (array $a) {
                    if (! isset(self::JOBS[$a['name']])) {
                        throw new ToolError('Unknown job.');
                    }
                    $code = Artisan::call($a['name']);
                    $output = trim(Artisan::output());

                    return Result::ok(['exit_code' => $code, 'output' => mb_substr($output, -4000)], "{$a['name']} finished with exit code {$code}.");
                }),
        ];
    }
}
