<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #052338; line-height: 1.5;">
    <p>The bank statement is due for {{ $cycles->count() === 1 ? 'this cycle' : 'these cycles' }}:</p>
    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; font-size: 14px;">
        @foreach ($cycles as $cycle)
            <tr>
                <td style="border-bottom: 1px solid #e5e7eb;"><strong>{{ $cycle['account'] }}</strong></td>
                <td style="border-bottom: 1px solid #e5e7eb;">{{ $cycle['cycle'] }} · {{ $cycle['dates'] }}</td>
                <td style="border-bottom: 1px solid #e5e7eb; color: {{ $cycle['overdue'] ? '#B42318' : '#052338' }};">{{ $cycle['overdue'] ? 'Overdue by '.$cycle['days_late'].' days' : ($cycle['days_late'] > 0 ? 'Ended '.$cycle['days_late'].' days ago' : 'Ends today') }}</td>
            </tr>
        @endforeach
    </table>
    <p>Download the statement from the bank up to the last day of the cycle and upload it here:<br><a href="{{ $url }}" style="color: #FF4B14;">{{ $url }}</a></p>
    <p>Gala Guests Accounting</p>
</body>
</html>
