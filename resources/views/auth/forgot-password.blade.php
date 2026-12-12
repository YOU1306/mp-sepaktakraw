@extends('layouts.auth')

@section('title', 'Forgot Password')

@section('content')
    <h1 class="text-2xl font-bold text-stone-900 mb-2">Reset your password</h1>
    <p class="text-sm text-stone-600 mb-6">Enter the email address registered with your approved account. We will send a secure, time-limited reset link.</p>

    @if (session('status'))
        <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    @error('email')
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</div>
    @enderror

    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="mb-1 block text-sm font-medium text-stone-700">Registered email address</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="email"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600">
        </div>

        <button type="submit" class="w-full rounded-lg bg-emerald-800 py-2.5 font-medium text-white hover:bg-emerald-900">
            Email password reset link
        </button>
    </form>

    <p class="mt-6 text-center text-sm">
        <a href="{{ route('login') }}" class="font-medium text-emerald-800 hover:underline">Return to login</a>
    </p>
@endsection
