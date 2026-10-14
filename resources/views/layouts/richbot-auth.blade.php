<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>RichBot 9000</title>
    <style>
        :root {
            --rb-bg: #0f1419;
            --rb-panel: #1a2330;
            --rb-border: #2c3a4d;
            --rb-text: #e8eef5;
            --rb-muted: #b7c9db;
            --rb-accent: #3d8bfd;
        }
        html, body {
            margin: 0;
            min-height: 100%;
            background: var(--rb-bg);
            color: var(--rb-text);
            font-family: system-ui, sans-serif;
        }
        a { color: var(--rb-accent); text-decoration: none; }
        .rb-card {
            background: var(--rb-panel);
            border: 1px solid var(--rb-border);
            border-radius: 10px;
            padding: 1rem;
            max-width: 420px;
            margin: 4rem auto;
        }
        h1 { font-size: 1.6rem; margin: 0 0 0.35rem; }
        label { display: block; }
        input {
            width: 100%;
            box-sizing: border-box;
            background: #0f1419;
            color: #e8eef5;
            border: 1px solid var(--rb-border);
            border-radius: 6px;
            padding: 0.45rem 0.6rem;
            margin: 0.25rem 0 0.75rem;
        }
        button {
            background: var(--rb-accent);
            color: #fff;
            border: 0;
            border-radius: 6px;
            padding: 0.45rem 0.9rem;
            cursor: pointer;
        }
        .rb-muted { color: var(--rb-muted); }
        .rb-error { color: #f3b4b4; }
        .rb-ok { color: #b7e3c5; }
    </style>
</head>
<body>
    @yield('content')
</body>
</html>
