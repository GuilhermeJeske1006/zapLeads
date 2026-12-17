@php
    $brand = app(\App\Services\WhiteLabel\BrandContext::class);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $brand->theme() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Acesso negado') }} — {{ $brand->name() }}</title>
    <x-brand-favicon />
    @vite(['resources/css/app.css'])
    <x-brand-theme />
</head>
<body class="bg-gray-950 text-gray-100 antialiased">
<main class="min-h-dvh flex items-center justify-center p-6">
    <div class="ui-card w-full max-w-sm space-y-4 text-center">
        <div class="flex flex-col items-center gap-2">
            <img src="{{ $brand->logoUrl() }}" alt="{{ $brand->name() }}" class="h-10 w-10 object-contain">
            <x-brand-wordmark :name="$brand->name()" class="text-sm text-gray-300" />
        </div>
        <h1 class="text-xl font-semibold text-white">{{ __('Acesso negado') }}</h1>
        <p class="text-sm text-gray-400">{{ __('Sua conta não tem acesso a este endereço ou recurso.') }}</p>
        @auth
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="ui-btn ui-btn-primary w-full">{{ __('Sair e entrar com outra conta') }}</button>
            </form>
        @endauth
        <a href="{{ url('/') }}" class="ui-btn ui-btn-secondary w-full">{{ __('Voltar ao início') }}</a>
    </div>
</main>
</body>
</html>
