<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $surveyTitle }}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h1 style="font-size: 22px;">{{ $surveyTitle }}</h1>
    @if (!empty($surveyDescription))
        <p>{{ $surveyDescription }}</p>
    @endif
    <p>Please take a few minutes to complete this survey{{ $contactName ? ', '.$contactName : '' }}.</p>
    <p>
        <a href="{{ $url }}" style="display:inline-block;background:#3d8bfd;color:#fff;padding:12px 22px;text-decoration:none;border-radius:6px;font-weight:bold;">
            Open survey
        </a>
    </p>
    <p style="color:#666;font-size:13px;">This link is unique to you. If the button does not work, copy this URL:</p>
    <p style="word-break:break-all;font-size:13px;">{{ $url }}</p>
</body>
</html>
