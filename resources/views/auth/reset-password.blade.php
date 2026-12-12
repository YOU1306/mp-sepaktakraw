@extends('layouts.auth')

@section('title', 'Reset Password')

@section('content')
    <h1 class="text-2xl font-bold text-stone-900 mb-2">Choose a new password</h1>
    <p class="text-sm text-stone-600 mb-6">Use at least eight characters with letters and numbers.</p>

    @if ($errors->any())
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('password.update') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <div>
            <label for="email" class="mb-1 block text-sm font-medium text-stone-700">Registered email address</label>
            <input id="email" type="email" name="email" value="{{ old('email', $request->email) }}" required autofocus autocomplete="email"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600">
        </div>

        <div>
            <label for="password" class="mb-1 block text-sm font-medium text-stone-700">New password</label>
            <input id="password" type="password" name="password" required autocomplete="new-password"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600">
        </div>

        <div>
            <label for="password_confirmation" class="mb-1 block text-sm font-medium text-stone-700">Confirm new password</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600">
        </div>

        <button type="submit" class="w-full rounded-lg bg-emerald-800 py-2.5 font-medium text-white hover:bg-emerald-900">
            Reset password
        </button>
    </form>
@endsection
