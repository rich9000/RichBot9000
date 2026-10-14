<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }} — takeaway</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 700px; margin: 0 auto; padding: 20px;">
    <h1 style="font-size: 22px;">{{ $title }}</h1>
    <p style="color:#666;">{{ $startsAt }}@if (!empty($durationMinutes)) · {{ $durationMinutes }} minutes@endif</p>
    @if (!empty($presenter))
    <p>Presenter: {{ $presenter }}</p>
    @endif

    <h2 style="font-size: 16px;">Attendees</h2>
    <ul>
        @foreach ($attendees as $row)
        <li>{{ $row['name'] }}@if (!empty($row['joined'])) (joined)@else (invited)@endif</li>
        @endforeach
    </ul>

    @if (!empty($agenda))
    <h2 style="font-size: 16px;">Agenda</h2>
    <ul>
        @foreach ($agenda as $item)
        <li>{{ $item['title'] }}@if (!empty($item['extra'])) — {{ $item['extra'] }}@endif</li>
        @endforeach
    </ul>
    @endif

    @if (!empty($minutes))
    <h2 style="font-size: 16px;">Minutes</h2>
    <div style="white-space: pre-wrap;">{{ $minutes }}</div>
    @endif

    @if (!empty($actionItems))
    <h2 style="font-size: 16px;">Action items</h2>
    <table style="border-collapse: collapse; width: 100%;">
        <thead>
            <tr>
                <th align="left" style="border-bottom:1px solid #ddd; padding:6px;">Item</th>
                <th align="left" style="border-bottom:1px solid #ddd; padding:6px;">Owner</th>
                <th align="left" style="border-bottom:1px solid #ddd; padding:6px;">Due</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($actionItems as $item)
            <tr>
                <td style="padding:6px; border-bottom:1px solid #eee;">{{ $item['title'] }}</td>
                <td style="padding:6px; border-bottom:1px solid #eee;">{{ $item['owner'] }}</td>
                <td style="padding:6px; border-bottom:1px solid #eee;">{{ $item['due'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if (!empty($transcripts))
    <h2 style="font-size: 16px;">Transcripts</h2>
    @foreach ($transcripts as $row)
    <p><strong>{{ $row['recorder'] }}</strong> · {{ $row['kind'] }}</p>
    <div style="white-space: pre-wrap; color:#444;">{{ $row['text'] ?: '(none)' }}</div>
    @endforeach
    @endif

    @if (!empty($url))
    <p><a href="{{ $url }}">Open the meeting in RichBot</a></p>
    @endif
</body>
</html>
