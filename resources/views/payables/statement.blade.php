<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1f2937; }
    h1 { font-size: 14pt; margin: 0 0 4px; }
    .muted { color: #6b7280; }
    table { width: 100%; border-collapse: collapse; margin-top: 12px; }
    th, td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; text-align: left; }
    th { background: #f3f4f6; font-size: 8pt; }
    .num { text-align: right; }
    .parties td { border: none; vertical-align: top; width: 50%; padding: 0; }
    .total td { font-weight: bold; border-top: 2px solid #1f2937; }
</style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <div class="muted">No. {{ $number }} &middot; Date {{ $date }} &middot; Period {{ $period }}</div>

    <table class="parties" style="margin-top: 14px;">
        <tr>
            <td>
                <strong>Supplier (payee)</strong><br>
                {{ $supplier->name }}<br>
                @if ($supplier->address){{ $supplier->address }}<br>@endif
                {{ $supplier->trn ? 'TRN '.$supplier->trn : 'Not registered for VAT' }}
            </td>
            <td>
                <strong>Customer (payer)</strong><br>
                {{ $company->legal_name }}<br>
                @if ($company->address){{ $company->address }}<br>@endif
                @if ($company->trn)TRN {{ $company->trn }}@endif
            </td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>{{ $kind === 'referral' ? 'Fee document date' : 'Check-out' }}</th>
                <th>{{ $kind === 'referral' ? 'Fee document' : 'Reservation' }}</th>
                <th>Property</th>
                @if ($kind === 'referral')
                    <th class="num">Fee base (AED)</th>
                    <th class="num">Rate</th>
                @endif
                <th class="num">Amount (AED)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $line['date'] }}</td>
                    <td>{{ $line['reference'] }}</td>
                    <td>{{ $line['property'] }}</td>
                    @if ($kind === 'referral')
                        <td class="num">{{ \App\Support\Money::format(\App\Support\Money::decimal($line['base'])) }}</td>
                        <td class="num">{{ $line['percent'] }}%</td>
                    @endif
                    <td class="num">{{ \App\Support\Money::format(\App\Support\Money::decimal($line['amount'])) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="{{ $kind === 'referral' ? 5 : 3 }}">Total payable (no VAT: the supplier is not registered for VAT)</td>
                <td class="num">{{ \App\Support\Money::format(\App\Support\Money::decimal($total)) }}</td>
            </tr>
        </tbody>
    </table>

    <p class="muted" style="margin-top: 14px;">
        @if ($kind === 'referral')
            Commission is the agreed percentage of the management fee base on the properties the agent introduced,
            paid out of Gala Guests' fee. Fee credit notes reduce it. Payable by {{ $payBy }}.
        @else
            Self-billed invoice: issued by {{ $company->legal_name }} on behalf of {{ $supplier->name }}, as agreed between them,
            for the cleaning of the stays that checked out in {{ $period }}. Payable by {{ $payBy }}.
        @endif
    </p>
</body>
</html>
