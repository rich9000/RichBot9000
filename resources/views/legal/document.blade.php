@extends('layouts.base')

@section('full_content')
    <style>
        .rb-legal {
            --rb-red: #ff2d20;
            --rb-cyan: #5ce1ff;
            --rb-ink: #0b0b0c;
            --rb-panel: #141416;
            --rb-line: #2a2a2e;
            color: #e8e8ea;
            background: var(--rb-ink);
            min-height: 70vh;
        }
        .rb-legal-wrap {
            max-width: 820px;
            margin: 0 auto;
            padding: 2.5rem 1.25rem 4.5rem;
        }
        .rb-legal-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem 1.25rem;
            margin-bottom: 1.75rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--rb-line);
            font-size: 0.92rem;
        }
        .rb-legal-nav a {
            color: #c9c9cf;
            text-decoration: none;
        }
        .rb-legal-nav a:hover,
        .rb-legal-nav a.is-on {
            color: var(--rb-cyan);
        }
        .rb-legal-doc h1 {
            font-family: 'Orbitron', 'Figtree', sans-serif;
            font-size: clamp(1.7rem, 4vw, 2.4rem);
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 0 0 0.5rem;
        }
        .rb-legal-doc .rb-legal-meta {
            color: #9a9aa3;
            margin-bottom: 2rem;
        }
        .rb-legal-doc h2 {
            font-size: 1.15rem;
            margin: 2rem 0 0.75rem;
            color: #fff;
        }
        .rb-legal-doc p,
        .rb-legal-doc li {
            color: #c9c9cf;
            line-height: 1.65;
        }
        .rb-legal-doc ul, .rb-legal-doc ol {
            padding-left: 1.25rem;
        }
        .rb-legal-doc li + li {
            margin-top: 0.35rem;
        }
        .rb-legal-doc a {
            color: var(--rb-cyan);
        }
        .rb-legal-callout {
            background: var(--rb-panel);
            border: 1px solid var(--rb-line);
            border-radius: 10px;
            padding: 1rem 1.15rem;
            margin: 1.25rem 0;
        }
    </style>
    <div class="rb-legal">
        <div class="rb-legal-wrap">
            <nav class="rb-legal-nav" aria-label="Legal">
                <a href="{{ url('/') }}">Home</a>
                <a href="{{ url('/how-it-works') }}">How it works</a>
                <a href="{{ route('legal.terms') }}" class="{{ request()->routeIs('legal.terms') ? 'is-on' : '' }}">Terms of Service</a>
                <a href="{{ route('legal.privacy') }}" class="{{ request()->routeIs('legal.privacy') ? 'is-on' : '' }}">Privacy Policy</a>
            </nav>
            <article class="rb-legal-doc">
                @yield('legal')
            </article>
        </div>
    </div>
@endsection
