@extends('layouts.auth')

@section('title', 'Confirm Password')

@section('content')
    <h1 class="text-2xl font-bold text-stone-900 mb-2">Confirm your password</h1>
    <p class="text-sm text-stone-600 mb-6">This security-sensitive action requires your current password.</p>

    @if ($errors->any())
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-4">
        @csrf
        <div>
            <label for="password" class="mb-1 block text-sm font-medium text-stone-700">Current password</label>
            <input id="password" type="password" name="password" required autofocus autocomplete="current-password"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600">
        </div>

        <button type="submit" class="w-full rounded-lg bg-emerald-800 py-2.5 font-medium text-white hover:bg-emerald-900">
            Confirm password
        </button>
    </form>
@endsection
