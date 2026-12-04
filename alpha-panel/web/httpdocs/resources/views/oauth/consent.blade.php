<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name', 'AlphaPanel') }} — {{ __('Authorize app') }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-gray-50 dark:bg-gray-900 flex items-center justify-center p-4">
<div class="w-full max-w-md">
    <div class="text-center mb-8">
        <img src="/img/AlphaPanel-logo.svg?v=2" alt="AlphaPanel" class="h-12 mx-auto mb-4">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Authorize app') }}</h1>
    </div>

    <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-sm border border-gray-200 dark:border-gray-700 p-8">
        <p class="text-sm text-gray-700 dark:text-gray-300">
            {{ __('An app is requesting access to your AlphaPanel account (:name).', ['name' => $user->email]) }}
        </p>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            {{ __('Only approve if you started this sign-in yourself from the AlphaPanel app.') }}
        </p>
        <p class="mt-3 font-mono text-xs text-gray-500 dark:text-gray-400 break-all">{{ $redirect_uri }}</p>

        <p class="mt-4 text-xs font-medium text-gray-700 dark:text-gray-300">{{ __('Requested access') }}</p>
        <p class="mt-1 font-mono text-xs text-gray-500 dark:text-gray-400">{{ $scopes === ['*'] ? __('Full access') : implode(', ', $scopes) }}</p>

        <form method="POST" action="{{ route('oauth.authorize.approve') }}" class="mt-6 flex gap-3">
            @csrf
            <input type="hidden" name="redirect_uri" value="{{ $redirect_uri }}">
            <input type="hidden" name="state" value="{{ $state }}">
            @if($scope)
                <input type="hidden" name="scope" value="{{ $scope }}">
            @endif
            <input type="hidden" name="code_challenge" value="{{ $code_challenge }}">
            <input type="hidden" name="code_challenge_method" value="{{ $code_challenge_method }}">
            <a href="{{ $deny_url }}" class="flex-1 text-center rounded-lg border border-gray-300 dark:border-gray-600 px-4 py-2.5 text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('Deny') }}</a>
            <button type="submit" class="flex-1 rounded-lg bg-accent px-4 py-2.5 text-sm font-medium text-white hover:opacity-90">{{ __('Allow') }}</button>
        </form>
    </div>
</div>
</body>
</html>
