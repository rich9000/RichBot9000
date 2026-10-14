<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $display->name }} · Live display</title>
    <style>
        html, body { margin: 0; height: 100%; background: #0b0b0c; color: #e8e8ea; }
        iframe {
            display: block;
            width: 100%;
            height: 100%;
            border: 0;
            background: #0b0b0c;
        }
    </style>
</head>
<body>
    <iframe
        id="screen"
        title="Live display"
        sandbox="allow-scripts allow-forms"
        srcdoc="{{ $payload['html_document'] }}"
    ></iframe>
    <script>
        const id = @json($display->id);
        const sig = @json($sig);
        const frame = document.getElementById('screen');
        let stamp = @json($payload['updated_at']);
        async function poll() {
            try {
                const res = await fetch('/api/displays/shared/' + id + '?sig=' + encodeURIComponent(sig), {
                    headers: { Accept: 'application/json' }
                });
                if (!res.ok) return;
                const data = await res.json();
                if (data.updated_at && data.updated_at !== stamp) {
                    stamp = data.updated_at;
                    frame.srcdoc = data.html_document || '';
                }
            } catch (e) { /* keep last frame */ }
        }
        setInterval(poll, 2000);
    </script>
</body>
</html>
