@php use App\Support\Money; use App\Models\BankLineMatch; $m = fn (int $fils) => Money::format(Money::decimal($fils)); $a = $r['account']; @endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Bank reconciliation {{ $a->name }} {{ $r['from'] }} to {{ $r['to'] }}</title>
<style>
    @page { margin: 36px 36px 60px 36px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #052338; line-height: 1.4; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; padding: 4px 6px; }
    .brand { font-size: 18px; font-weight: bold; letter-spacing: 1px; }
    .title { font-size: 15px; font-weight: bold; text-align: right; }
    .rule { border-top: 2px solid #FF4B14; margin: 10px 0 12px 0; }
    .lines th { background: #E8EEF2; text-align: left; font-size: 7px; text-transform: uppercase; color: #2E4457; }
    .lines td, .summary td { border-bottom: 1px solid #E6E4E0; }
    .num { text-align: right; white-space: nowrap; }
    .total td { font-weight: bold; border-top: 1.5px solid #052338; }
    .small { font-size: 7.5px; color: #6A7581; }
    h2 { font-size: 11px; margin: 16px 0 4px 0; }
    .half { width: 62%; }
    .ok { color: #1B7A4B; font-weight: bold; } .bad { color: #B42318; font-weight: bold; }
    .footer { position: fixed; bottom: -42px; left: 0; right: 0; border-top: 1px solid #D5D2CC; padding-top: 5px; font-size: 7.5px; color: #6A7581; }
</style>
</head>
<body>
<div class="footer">{{ $company->legal_name }} · Bank reconciliation statement · {{ $a->name }} · {{ $r['from'] }} to {{ $r['to'] }} · generated {{ $r['generated'] }} Dubai</div>
<table><tr>
    <td style="padding:0"><div class="brand">GALA GUESTS</div><div class="small">{{ $company->legal_name }}@if ($company->trn) · TRN {{ $company->trn }}@endif</div></td>
    <td style="padding:0"><div class="title">Bank reconciliation statement</div><div class="num">{{ \Carbon\CarbonImmutable::parse($r['from'])->format('d M Y') }} – {{ \Carbon\CarbonImmutable::parse($r['to'])->format('d M Y') }}</div></td>
</tr></table>
<div class="rule"></div>
<div><strong>{{ $a->name }}</strong> · {{ $a->bank }} · IBAN {{ $a->maskedIban() }} · {{ $a->currency }} · {{ \App\Models\BankAccount::TYPES[$a->type] ?? $a->type }} · ledger account {{ $a->glCode() }} {{ $a->ledgerAccount?->name }}</div>
<div class="small">Cycles: {{ $r['statuses'] ?: 'none in this range' }}@if ($r['locked']) · all locked @endif</div>

<h2>Statement ({{ $r['currency'] }})</h2>
<table class="summary half">
    <tr><td>Opening balance</td><td class="num">{{ $m($r['opening_fils']) }}</td></tr>
    <tr><td>Money in</td><td class="num">{{ $m($r['money_in_fils']) }}</td></tr>
    <tr><td>Money out</td><td class="num">{{ $m($r['money_out_fils']) }}</td></tr>
    <tr class="total"><td>Closing balance</td><td class="num">{{ $m($r['closing_fils']) }}</td></tr>
</table>

<h2>Reconciliation (AED)</h2>
<table class="summary half">
    <tr><td>Balance per bank statement at {{ \Carbon\CarbonImmutable::parse($r['to'])->format('d M Y') }}</td><td class="num">{{ $m($r['bank_aed_fils']) }}</td></tr>
    <tr><td>Less: on the bank statement, not yet in the ledger ({{ $r['unposted']->count() }})</td><td class="num">{{ $m(-$r['unposted_fils']) }}</td></tr>
    <tr><td>Add: in the ledger, not yet on the bank statement ({{ $r['outstanding']->count() }})</td><td class="num">{{ $m($r['outstanding_fils']) }}</td></tr>
    <tr class="total"><td>Balance per ledger, account {{ $a->glCode() }}</td><td class="num">{{ $m($r['ledger_fils']) }}</td></tr>
    <tr><td>Difference</td><td class="num {{ $r['ties'] ? 'ok' : 'bad' }}">{{ $m($r['difference_fils']) }}</td></tr>
</table>
<p class="{{ $r['reconciled'] ? 'ok' : ($r['ties'] ? '' : 'bad') }}">
    @if ($r['reconciled']) Reconciled to zero: every bank line is matched and the bank balance equals the ledger balance.
    @elseif ($r['ties']) The bank balance and the ledger balance agree once the reconciling items listed below are taken into account.
    @else The bank balance and the ledger balance do not agree. The difference above is unexplained. @endif
</p>

@if ($r['unposted']->isNotEmpty() || $r['outstanding']->isNotEmpty())
    <h2>Reconciling items</h2>
    <table class="lines">
        <thead><tr><th>Item</th><th>Date</th><th>Reference</th><th>Description</th><th class="num">Amount</th></tr></thead>
        <tbody>
        @foreach ($r['unposted'] as $l)<tr><td>On the bank, not in the ledger</td><td>{{ $l->booked_on->format('d M Y') }}</td><td>{{ $l->reference }}</td><td>{{ $l->description }}</td><td class="num">{{ Money::format($l->amount) }}</td></tr>@endforeach
        @foreach ($r['outstanding'] as $row)<tr><td>In the ledger, not on the bank</td><td>{{ $row['entry']->entry_date->format('d M Y') }}</td><td>{{ $row['entry']->ref }}</td><td>{{ $row['entry']->description }}</td><td class="num">{{ $m($row['amount']) }}</td></tr>@endforeach
        </tbody>
    </table>
@endif

<h2>Bank lines ({{ $r['lines']->count() }})</h2>
<table class="lines">
    <thead><tr><th>Date</th><th>Reference</th><th>Description</th><th class="num">Amount</th><th class="num">Balance</th><th>Matched to</th><th>Journal</th></tr></thead>
    <tbody>
    @forelse ($r['lines'] as $l)
        <tr>
            <td style="white-space:nowrap">{{ $l->booked_on->format('d M Y') }}</td><td>{{ $l->reference }}</td><td>{{ $l->description }}</td>
            <td class="num">{{ Money::format($l->amount_fcy ?? $l->amount) }}</td><td class="num">{{ $l->running_balance !== null ? Money::format($l->running_balance) : '' }}</td>
            <td>@forelse ($l->matches as $match)
                    @if ($match->kind === BankLineMatch::VARIANCE){{ $match->categoryLabel() }} {{ Money::format($match->amount) }}: {{ $match->note }}@else{{ $match->expected?->description ?? $match->categoryLabel().($match->note ? ': '.$match->note : '') }}@endif<br>
                @empty <span class="bad">Not matched</span> @endforelse</td>
            <td>{{ $l->matches->map(fn ($x) => $x->journalEntry?->ref)->filter()->unique()->implode(', ') }}</td>
        </tr>
    @empty
        <tr><td colspan="7">No bank lines in this range.</td></tr>
    @endforelse
    </tbody>
</table>

<h2>Source files</h2>
<table class="lines">
    <thead><tr><th>File</th><th>SHA-256</th></tr></thead>
    <tbody>
    @forelse ($r['lines']->pluck('import')->filter()->unique('id') as $import)<tr><td>{{ $import->original_name }}</td><td style="font-size:7px">{{ $import->sha256 }}</td></tr>
    @empty <tr><td colspan="2">None.</td></tr> @endforelse
    </tbody>
</table>
</body>
</html>
