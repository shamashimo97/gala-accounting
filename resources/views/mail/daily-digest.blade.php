<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #052338; line-height: 1.5;">
    <p style="font-size: 16px;"><strong>Good morning.</strong> {{ $digest['attention'] ? $digest['attention'].' area(s) need a person today.' : 'Nothing needs a person today.' }}</p>
    @foreach ($digest['sections'] as $section)
        <h3 style="margin: 18px 0 6px; font-size: 14px; color: #052338; border-bottom: 2px solid #FF4B14; display: inline-block;">{{ $section['title'] }}</h3>
        <ul style="margin: 0; padding-left: 18px;">
            @foreach ($section['items'] as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
        @if ($section['url'])
            <p style="margin: 4px 0 0;"><a href="{{ $section['url'] }}" style="color: #FF4B14;">Open</a></p>
        @endif
    @endforeach
    <p style="margin-top: 24px;"><a href="{{ $url }}" style="color: #FF4B14;">Today page</a> · Gala Guests Accounting</p>
</body>
</html>
