@extends('layouts.richbot-auth')

@section('content')
    <div class="rb-card">
        <h1>RichBot 9000</h1>
        <p class="rb-muted">Reset your password</p>

        @if (session('status'))
            <p class="rb-ok">{{ session('status') }}</p>
        @endif

        <form method="POST" action="{{ route('password.email') }}">
            @csrf
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus>
            @error('email')
                <p class="rb-error">{{ $message }}</p>
            @enderror
            <button type="submit">Email password reset link</button>
        </form>

        <p class="rb-muted"><a href="/app/login">Back to sign in</a></p>
    </div>
@endsection
