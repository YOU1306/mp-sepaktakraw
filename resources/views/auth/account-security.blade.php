@extends('layouts.auth')

@section('title', 'Account Security')

@section('content')
    <h1 class="text-2xl font-bold text-stone-900 mb-2">Account security</h1>
    <p class="text-sm text-stone-600 mb-6">Protect your account with an authenticator application.</p>

    @if (session('status'))
        <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (! $user->two_factor_secret)
        <p class="mb-4 text-sm text-stone-700">Two-factor authentication is currently off. Enabling it requires your password, then a six-digit code from Google Authenticator, Microsoft Authenticator, Authy or another compatible application.</p>
        <form method="POST" action="{{ route('two-factor.enable') }}">
            @csrf
            <button type="submit" class="w-full rounded-lg bg-emerald-800 py-2.5 font-medium text-white hover:bg-emerald-900">
                Enable two-factor authentication
            </button>
        </form>
    @elseif (! $user->two_factor_confirmed_at)
        <div class="mb-5 rounded-lg border border-stone-200 bg-white p-4 text-center">
            <p class="mb-3 text-sm text-stone-700">Scan this QR code with your authenticator application.</p>
            <div class="mx-auto inline-block max-w-full overflow-auto">{!! $user->twoFactorQrCodeSvg() !!}</div>
        </div>

        <form method="POST" action="{{ route('two-factor.confirm') }}" class="space-y-4">
            @csrf
            <div>
                <label for="code" class="mb-1 block text-sm font-medium text-stone-700">Six-digit authenticator code</label>
                <input id="code" type="text" name="code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required autocomplete="one-time-code"
                    class="w-full rounded-lg border border-stone-300 px-3 py-2 text-center font-mono tracking-widest focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600">
            </div>
            <button type="submit" class="w-full rounded-lg bg-emerald-800 py-2.5 font-medium text-white hover:bg-emerald-900">Confirm and activate</button>
        </form>

        <form method="POST" action="{{ route('two-factor.disable') }}" class="mt-3">
            @csrf
            @method('DELETE')
            <button type="submit" class="w-full rounded-lg border border-stone-300 py-2 text-sm font-medium text-stone-700 hover:bg-stone-50">Cancel setup</button>
        </form>
    @else
        <div class="mb-5 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">
            Two-factor authentication is active.
        </div>

        <div class="mb-5">
            <h2 class="mb-2 font-semibold text-stone-900">Recovery codes</h2>
            <p class="mb-3 text-xs text-stone-600">Store these codes securely. Each code can be used once if your authenticator is unavailable.</p>
            <div class="grid grid-cols-2 gap-2 rounded-lg bg-stone-100 p-3 font-mono text-xs">
                @forelse ($recoveryCodes as $code)
                    <span>{{ $code }}</span>
                @empty
                    <span class="col-span-2 text-stone-500">Regenerate codes if none are available.</span>
                @endforelse
            </div>
        </div>

        <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
            @csrf
            <button type="submit" class="w-full rounded-lg border border-emerald-300 py-2 text-sm font-medium text-emerald-800 hover:bg-emerald-50">Generate new recovery codes</button>
        </form>

        <form method="POST" action="{{ route('two-factor.disable') }}" class="mt-3">
            @csrf
            @method('DELETE')
            <button type="submit" class="w-full rounded-lg border border-red-300 py-2 text-sm font-medium text-red-700 hover:bg-red-50">Disable two-factor authentication</button>
        </form>
    @endif

    <p class="mt-6 text-center text-sm">
        <a href="{{ route('dashboard') }}" class="font-medium text-emerald-800 hover:underline">Return to dashboard</a>
    </p>
@endsection
