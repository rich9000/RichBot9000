@extends('layouts.base')

@section('title', 'Download RichBot')

@section('full_content')
    <style>
        .rb-dl {
            --rb-red: #ff2d20;
            --rb-cyan: #5ce1ff;
            --rb-ink: #0b0b0c;
            --rb-panel: #141416;
            --rb-line: #2a2a2e;
            color: #e8e8ea;
            background: var(--rb-ink);
            min-height: 70vh;
        }
        .rb-dl-wrap {
            max-width: 640px;
            margin: 0 auto;
            padding: 2.5rem 1.25rem 4.5rem;
        }
        .rb-dl-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem 1.25rem;
            margin-bottom: 1.75rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--rb-line);
            font-size: 0.92rem;
        }
        .rb-dl-nav a { color: #c9c9cf; text-decoration: none; }
        .rb-dl-nav a:hover { color: var(--rb-cyan); }
        .rb-dl h1 {
            font-family: 'Orbitron', 'Figtree', sans-serif;
            font-size: clamp(1.7rem, 4vw, 2.4rem);
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 0 0 0.5rem;
        }
        .rb-dl-lead { color: #c9c9cf; margin-bottom: 1.5rem; }
        .rb-dl-card {
            background: var(--rb-panel);
            border: 1px solid var(--rb-line);
            border-radius: 12px;
            padding: 1.25rem 1.3rem 1.4rem;
            margin-bottom: 1.25rem;
        }
        .rb-dl-ver {
            font-family: 'Orbitron', 'Figtree', sans-serif;
            font-size: 1.6rem;
            letter-spacing: 0.04em;
            margin: 0 0 0.35rem;
        }
        .rb-dl-meta { color: #9a9aa3; margin: 0 0 1rem; }
        .rb-dl-meta span { display: inline-block; margin-right: 0.85rem; }
        .rb-dl-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.65rem;
        }
        .rb-dl-note { color: #c9c9cf; margin: 0.85rem 0 0; font-size: 0.95rem; }
        .rb-dl-note li + li { margin-top: 0.4rem; }
        .rb-dl a.rb-cyan { color: var(--rb-cyan); }
    </style>
    <div class="rb-dl">
        <div class="rb-dl-wrap">
            <nav class="rb-dl-nav" aria-label="Download">
                <a href="{{ url('/') }}">Home</a>
                <a href="{{ url('/app') }}">Open in browser</a>
                <a href="{{ url('/app/mobile') }}">Chat only</a>
            </nav>
            <h1>Get the Android app</h1>
            <p class="rb-dl-lead">
                A Capacitor wrapper around chat and call. Same account as the website.
                Not on the Play Store. You install the APK yourself.
            </p>

            <div class="rb-dl-card">
                @if($apk['available'])
                    <p class="rb-dl-ver">Version {{ $apk['version'] }}</p>
                    <p class="rb-dl-meta">
                        <span>Build {{ $apk['version_code'] }}</span>
                        @if($apk['size_label'])<span>{{ $apk['size_label'] }}</span>@endif
                        @if($apk['built_label'])<span>{{ $apk['built_label'] }}</span>@endif
                    </p>
                    <div class="rb-dl-actions">
                        <a class="btn btn-primary btn-lg" href="{{ route('download.android') }}">Download APK</a>
                        <a class="btn btn-outline-light btn-lg" href="{{ url('/app') }}">Use in browser</a>
                    </div>
                    <p class="rb-dl-note">File: <code>{{ $apk['download_name'] }}</code></p>
                @else
                    <p class="rb-dl-ver">No package yet</p>
                    <p class="rb-dl-meta">The Android build has not been published to this server.</p>
                    <a class="btn btn-primary btn-lg" href="{{ url('/app') }}">Open in browser</a>
                @endif
            </div>

            <div class="rb-dl-card">
                <h2 style="font-size:1.05rem;margin:0 0 0.75rem">Install on a phone</h2>
                <ol class="rb-dl-note" style="padding-left:1.2rem;margin:0">
                    <li>Open this page on the Android phone.</li>
                    <li>Tap Download APK. Allow installs from the browser if Android asks.</li>
                    <li>Open the file and install. First launch asks for the microphone when you talk or call.</li>
                </ol>
                <p class="rb-dl-note">
                    iPhone: there is no App Store build. Use Safari at
                    <a class="rb-cyan" href="{{ url('/app') }}">/app</a>
                    or add <a class="rb-cyan" href="{{ url('/app/mobile') }}">/app/mobile</a> to the home screen.
                </p>
            </div>
        </div>
    </div>
@endsection
