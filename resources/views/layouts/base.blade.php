<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'The RichBOT 9000')</title>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://code.jquery.com/ui/1.13.3/themes/base/jquery-ui.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600|orbitron:500,700,800&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" integrity="sha512-SnH5WK+bZxgPHs44uWIX+LLJAJ9/2PkPKZ5QiAj6Ta86w+fsb2TkcmfRyVX3pBnMFcV7oQPJkl9QevSCWr3W6A==" crossorigin="anonymous" referrerpolicy="no-referrer" />

    <!-- Custom CSS for Ominous Feel -->
    <style>
        html, body {
            background-color: #0b0b0c;
            color: #e0e0e0;
            font-family: 'Figtree', sans-serif;
        }
        .rb-site-nav {
            background: #141416 !important;
            border-bottom: 1px solid #2a2a2e;
            padding: 0.65rem 0;
        }
        .rb-site-nav .navbar-brand {
            font-family: 'Orbitron', 'Figtree', sans-serif;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            font-size: 0.92rem;
            color: #e8e8ea !important;
        }
        .rb-site-nav .navbar-brand span {
            color: #ff2d20;
        }
        .rb-site-nav .nav-link {
            font-size: 0.9rem;
            padding: 0.45rem 0.85rem !important;
            color: #c9c9cf !important;
        }
        .rb-site-nav .nav-link:hover {
            color: #5ce1ff !important;
        }
        .rb-site-nav .rb-nav-cta {
            margin-left: 0.35rem;
            padding: 0.42rem 1.05rem;
            border-radius: 4px;
        }
        @media (max-width: 991px) {
            .rb-site-nav .rb-nav-cta {
                margin: 0.35rem 0.85rem 0.6rem;
                display: inline-block;
            }
        }
        .navbar, .dropdown-menu {
            background-color: #141416;
        }
        .navbar-brand, .nav-link, .dropdown-item {
            color: #e0e0e0 !important;
        }
        .navbar-brand:hover, .nav-link:hover, .dropdown-item:hover {
            color: #ff2d20 !important;
        }
        .btn-primary {
            background-color: #ff2d20;
            border-color: #ff2d20;
        }
        .btn-primary:hover {
            background-color: #e0261a;
            border-color: #d01c17;
        }
        .assistant-prompt, .remote-richbot {
            background-color: #333333;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 30px;
        }
        .assistant-prompt h2, .remote-richbot h2 {
            color: #ff2d20;
        }
    </style>

    <!-- Scripts -->
    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js" integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
    <!-- jQuery UI -->
    <script src="https://code.jquery.com/ui/1.13.3/jquery-ui.min.js" integrity="sha256-sw0iNNXmOJbQhYFuC9OF2kOlD5KQKe1y5lfBn4C9Sjg=" crossorigin="anonymous"></script>
    <!-- Bootstrap Bundle with Popper -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <!-- DataTables JS -->
    <script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.11.5/js/dataTables.bootstrap5.min.js"></script>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark rb-site-nav">
    <div class="container">
        <a class="navbar-brand" href="/">RichBot <span>9000</span></a>
        <button
            class="navbar-toggler"
            type="button"
            data-bs-toggle="collapse"
            data-bs-target="#rbSiteNav"
            aria-controls="rbSiteNav"
            aria-expanded="false"
            aria-label="Open menu"
        >
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="rbSiteNav">
            <ul class="navbar-nav ms-auto align-items-lg-center">
                <li class="nav-item">
                    <a class="nav-link" href="{{ url('/how-it-works') }}">How it works</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="{{ route('download') }}">Get the app</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="{{ route('merchandise.index') }}">Merch</a>
                </li>
                <li class="nav-item">
                    <a href="{{ config('app.url') }}/app" class="btn btn-primary rb-nav-cta">Enter the App</a>
                </li>
            </ul>
        </div>
    </div>
</nav>

@hasSection('full_content')
    @yield('full_content')
@else
<div class="container mt-5">
    @yield('content')
</div>
@endif





<style>
    footer img {
        opacity: 0.8;
        transition: opacity 0.3s ease;
    }

    footer img:hover {
        opacity: 1;
    }
</style>


<!-- Footer Section -->
<footer class="bg-dark text-light py-4">
    <div class="container">
        <div class="row align-items-center">
            <div class="col-md-6">
                <p class="mb-2">&copy; {{ date('Y') }} Richbot9000. All rights reserved.</p>
                <p class="mb-0">
                    <a href="{{ url('/how-it-works') }}" class="link-light me-3">How it works</a>
                    <a href="{{ route('legal.terms') }}" class="link-light me-3">Terms of Service</a>
                    <a href="{{ route('legal.privacy') }}" class="link-light">Privacy Policy</a>
                </p>
            </div>
            <div class="col-md-6 text-md-end">
                <img src="{{ asset('images/robot_overlord.webp') }}" alt="The RichBot 9000" class="img-fluid" style="max-width: 100px; border-radius: 8px;">
            </div>
        </div>
    </div>
</footer>



@stack('modals')
@stack('scripts')

</body>
</html>
