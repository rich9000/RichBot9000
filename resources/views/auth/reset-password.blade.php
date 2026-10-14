@extends('layouts.richbot-auth')

@section('content')
    <div class="rb-card">
        <h1>RichBot 9000</h1>

        @if (!empty($invalid))
            <p class="rb-error">This reset link is invalid or has expired.</p>
            <p class="rb-muted"><a href="{{ route('password.request') }}">Request a new link</a></p>
            <p class="rb-muted"><a href="/app/login">Back to sign in</a></p>
        @else
            <p class="rb-muted">Choose a new password</p>
            <form method="POST" action="{{ route('password.store') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $request->route('token') }}">

                <label for="email">Email</label>
                <input id="email" type="email" name="email" value="{{ old('email', $request->email) }}" required autofocus>
                @error('email')
                    <p class="rb-error">{{ $message }}</p>
                @enderror

                <label for="password">Password</label>
                <input id="password" type="password" name="password" required>
                @error('password')
                    <p class="rb-error">{{ $message }}</p>
                @enderror

                <label for="password_confirmation">Confirm password</label>
                <input id="password_confirmation" type="password" name="password_confirmation" required>

                <button type="submit">Reset password</button>
            </form>
            <p class="rb-muted"><a href="/app/login">Back to sign in</a></p>
        @endif
    </div>
@endsection
