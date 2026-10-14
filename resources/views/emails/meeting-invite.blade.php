<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h1 style="font-size: 22px;">{{ $title }}</h1>
    @if (!empty($startsAt))
    <p>{{ $startsAt }}@if (!empty($durationMinutes)) · {{ $durationMinutes }} minutes@endif</p>
    @endif
    @if (!empty($description))
    <p>{{ $description }}</p>
    @endif
    <p>You are invited{{ $memberName ? ', '.$memberName : '' }}.</p>
    <p>
        <a href="{{ $url }}" style="display:inline-block;background:#3d8bfd;color:#fff;padding:12px 22px;text-decoration:none;border-radius:6px;font-weight:bold;">
            Open meeting
        </a>
    </p>
    <p style="color:#666;font-size:13px;">This link is unique to you. You do not need to log in. If the button does not work, copy this URL:</p>
    <p style="word-break:break-all;font-size:13px;">{{ $url }}</p>
</body>
</html>
