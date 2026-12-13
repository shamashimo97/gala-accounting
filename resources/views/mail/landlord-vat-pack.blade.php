@php use App\Support\Money; @endphp
<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #1f2937; line-height: 1.5;">
    <p>Dear {{ $landlord->legal_name }},</p>

    <p>Attached is your VAT pack for <strong>{{ $r['label'] }}</strong>. Your return and payment are due by
        <strong>{{ \Carbon\CarbonImmutable::parse($r['due'])->format('d M Y') }}</strong>.</p>

    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; font-size: 14px;">
        <tr><td style="border-bottom: 1px solid #e5e7eb;">Box 1b · Standard rated supplies in Dubai</td><td align="right" style="border-bottom: 1px solid #e5e7eb;">{{ Money::format($r['boxes']['1b']['amount']) }}</td><td align="right" style="border-bottom: 1px solid #e5e7eb;">VAT {{ Money::format($r['boxes']['1b']['vat']) }}</td></tr>
        <tr><td style="border-bottom: 1px solid #e5e7eb;">Box 9 · Standard rated expenses (management fee)</td><td align="right" style="border-bottom: 1px solid #e5e7eb;">{{ Money::format($r['boxes']['9']['amount']) }}</td><td align="right" style="border-bottom: 1px solid #e5e7eb;">VAT {{ Money::format($r['boxes']['9']['vat']) }}</td></tr>
        <tr><td><strong>Box 14 · {{ $r['totals']['14']['label'] }}</strong></td><td></td><td align="right"><strong>{{ Money::format($r['totals']['14']['vat']) }}</strong></td></tr>
    </table>

    <p>The pack holds a summary laid out like the FTA's VAT201 form, the lines behind each box, and a copy of every
        invoice: the guest tax invoices issued in your name, and our management fee invoices to you.</p>

    <p>These figures cover only what Gala Guests handles for you. OTA host commissions and any other supplies or
        purchases of yours are not included. Filing the return and paying the FTA are yours to do.</p>

    <p>Gala Guests Vacation Homes</p>
</body>
</html>
