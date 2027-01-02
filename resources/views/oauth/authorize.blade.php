@extends('layouts.account', ['title' => 'Authorize workspace access'])
{{-- Legacy Passport compatibility only; current Flutter guests do not use this screen. --}}

@section('content')
    <section aria-labelledby="oauth-title">
        <h2 id="oauth-title">Connect your mobile app</h2>
        <p>
            <strong>{{ $client->name }}</strong> is requesting access to your private RebarCut workspace.
        </p>
        <p class="muted">Legacy account: {{ $user->getAttribute('email') }}.</p>

        @if(count($scopes) > 0)
            <ul>
                @foreach($scopes as $scope)
                    <li><strong>{{ $scope->id }}</strong> — {{ $scope->description }}</li>
                @endforeach
            </ul>
        @else
            <p>This app will receive access to your own RebarCut workspace.</p>
        @endif

        <form method="post" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit">Allow access</button>
        </form>
        <form method="post" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit">Deny</button>
        </form>
    </section>
@endsection
