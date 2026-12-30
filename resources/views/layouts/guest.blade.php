<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ \App\Support\Branding::name() }}</title>

    <x-brand-favicon />

    <meta name="theme-color" content="{{ \App\Support\Branding::BACKGROUND }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <x-brand-theme />
    <style>
        .wl-lab-grid {
            background-image: radial-gradient(circle, color-mix(in srgb, var(--color-gray-400) 18%, transparent) 1px, transparent 1px);
            background-size: 24px 24px;
        }
    </style>
</head>
<body class="bg-gray-950 text-gray-100 font-inter antialiased" style="background-color: var(--brand-bg, #030712);">
<div class="min-h-dvh flex">

    {{-- Left Panel --}}
    <div class="wl-side-panel hidden lg:flex lg:w-1/2 bg-gray-900 border-r border-gray-800 flex-col items-center justify-center p-12 relative overflow-hidden">
        <div class="wl-lab-grid absolute inset-0 opacity-60 pointer-events-none"></div>
        <div class="absolute inset-0 bg-linear-to-br from-green-600/12 via-transparent to-emerald-500/5 pointer-events-none"></div>
        <div class="absolute -top-40 -right-40 w-96 h-96 bg-green-500/8 rounded-full blur-3xl pointer-events-none"></div>
        <div class="absolute -bottom-40 -left-40 w-96 h-96 bg-emerald-500/6 rounded-full blur-3xl pointer-events-none"></div>

        <div class="relative z-10 max-w-md w-full">
            <div class="flex items-center gap-4 mb-9">
                <img src="{{ \App\Support\Branding::logoUrl() }}" alt="{{ \App\Support\Branding::name() }}" class="h-12 max-w-24 object-contain shrink-0 drop-shadow-sm">
                <div class="min-w-0">
                    <p class="wl-brand-title text-2xl text-white break-words">
                        <x-brand-wordmark :name="\App\Support\Branding::name()" />
                    </p>
                    <p class="text-gray-400 text-sm mt-0.5">{{ __('messages.whatsapp_automation_slogan') }}</p>
                </div>
            </div>

            <p class="text-gray-300 text-base mb-8 leading-relaxed">
                {{ __('messages.whatsapp_automation_full_desc') }}
            </p>

            <div class="space-y-3.5">
                <div class="flex items-start gap-3.5 rounded-xl border border-gray-800/80 bg-gray-950/40 p-3.5">
                    <div class="w-9 h-9 bg-green-600/15 border border-green-500/20 rounded-lg flex items-center justify-center shrink-0 mt-0.5">
                        <svg class="w-4 h-4 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-white text-sm font-medium">{{ __('messages.whatsapp_automation_feature') }}</p>
                        <p class="text-gray-400 text-xs mt-0.5 leading-relaxed">{{ __('messages.whatsapp_automation_subtitle') }}</p>
                    </div>
                </div>

                <div class="flex items-start gap-3.5 rounded-xl border border-gray-800/80 bg-gray-950/40 p-3.5">
                    <div class="w-9 h-9 bg-green-600/15 border border-green-500/20 rounded-lg flex items-center justify-center shrink-0 mt-0.5">
                        <svg class="w-4 h-4 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-white text-sm font-medium">{{ __('messages.ai_lead_capture') }}</p>
                        <p class="text-gray-400 text-xs mt-0.5 leading-relaxed">{{ __('messages.ai_prospecting_subtitle') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Right Panel --}}
    <div class="relative min-w-0 flex-1 flex flex-col items-center justify-center px-6 pb-8 pt-20 lg:p-12">
        <div class="absolute top-4 right-6 flex items-center gap-2">
            <a href="{{ route('lang.switch', 'pt_BR') }}"
               class="px-2 py-1 text-xs rounded {{ app()->getLocale() === 'pt_BR' ? 'brand-pill-active' : 'text-gray-400 hover:text-white' }}">PT</a>
            <a href="{{ route('lang.switch', 'es') }}"
               class="px-2 py-1 text-xs rounded {{ app()->getLocale() === 'es' ? 'brand-pill-active' : 'text-gray-400 hover:text-white' }}">ES</a>
        </div>

        {{-- Mobile logo --}}
        <div class="lg:hidden flex items-center gap-3 mb-8">
            <img src="{{ \App\Support\Branding::logoUrl() }}" alt="{{ \App\Support\Branding::name() }}" class="h-10 max-w-16 object-contain">
            <x-brand-wordmark :name="\App\Support\Branding::name()" class="text-xl text-white" />
        </div>

        <div class="wl-auth-wrap w-full max-w-sm">
            {{ $slot }}
        </div>
    </div>
</div>

@livewireScripts
</body>
</html>
