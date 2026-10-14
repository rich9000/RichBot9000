<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0f1419">
    <title>RichBot 9000</title>
    <script>
        window.appConfig = {
            domain: '{{ config('app.domain') }}',
            url: '{{ config('app.url') }}',
            wsPort: '{{ config('app.ws_port') }}',
            wsPortAlt: '{{ config('app.ws_port_alt') }}',
            wsUrl: 'wss://{{ config('app.domain') }}:{{ config('app.ws_port') }}',
            wsUrlAlt: 'wss://{{ config('app.domain') }}:{{ config('app.ws_port_alt') }}',
            apiUrl: '{{ config('app.url') }}/api'
        };
    </script>
    @vite(['resources/js/spa/main.js'])
</head>
<body>
    <div id="app"></div>
    <script src="/webapp_public/richbot-client.js"></script>
</body>
</html>
