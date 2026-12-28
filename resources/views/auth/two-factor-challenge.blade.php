@extends('layouts.app')

@section('title', 'Two-factor sign-in')

@section('content')
{{-- Second sign-in step (OPS-11). The session isn't fully signed in yet, so
     the layout shows no admin menu. --}}
<div style="max-width: 28rem;">
    <h1 class="h3">Two-factor sign-in</h1>
    <p class="text-muted">
        Open your authenticator app and type the 6-digit code for {{ config('app.name') }}.
        No phone? Type one of your recovery codes instead.
    </p>

    @if(session('status'))
        <div class="alert alert-info">{{ session('status') }}</div>
    @endif

    <form method="POST" action="{{ route('two-factor.challenge.verify') }}">
        @csrf
        <div class="mb-3">
            <label for="code" class="form-label">Code</label>
            <input id="code" name="code" class="form-control form-control-lg font-monospace @error('code') is-invalid @enderror"
                   autocomplete="one-time-code" spellcheck="false" autofocus required>
            @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn btn-primary">Verify</button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-3">
        @csrf
        <button type="submit" class="btn btn-link p-0">Cancel and log out</button>
    </form>

    <p class="small text-muted mt-4">Lost your phone and your recovery codes? Ask an administrator to reset your two-factor sign-in.</p>
</div>
@endsection
