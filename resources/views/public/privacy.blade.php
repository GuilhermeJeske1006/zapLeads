<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('privacy.title', ['empresa' => $empresa->nome], $locale) }}</title>
    <x-brand-favicon />
    @vite(['resources/css/app.css'])
    <x-brand-theme />
</head>
<body class="bg-gray-950 text-gray-100 min-h-screen">
    <main class="max-w-2xl mx-auto px-4 py-10">
        <article class="ui-card space-y-6">
            <header class="space-y-2">
                <h1 class="text-xl font-bold text-white">{{ __('privacy.title', ['empresa' => $empresa->nome], $locale) }}</h1>
                <p class="text-sm text-gray-400">
                    {{ __('privacy.controller', ['empresa' => $empresa->razao_social ?: $empresa->nome], $locale) }}
                    @if ($empresa->cnpj) CNPJ {{ $empresa->cnpj }}. @endif
                </p>
            </header>

            @foreach (__('privacy.sections', [], $locale) as $section)
                <section class="space-y-2">
                    <h2 class="text-base font-semibold text-white">{{ $section['title'] }}</h2>
                    @foreach ($section['body'] as $paragraph)
                        <p class="text-sm text-gray-300">{{ str_replace(':dias', (string) config('services.enrichment.discarded_retention_days'), $paragraph) }}</p>
                    @endforeach
                </section>
            @endforeach

            <section class="space-y-2">
                <h2 class="text-base font-semibold text-white">{{ __('privacy.contact_title', [], $locale) }}</h2>
                <p class="text-sm text-gray-300">{{ __('privacy.contact_reply', [], $locale) }}</p>
                @if ($empresa->email_privacidade)
                    <p class="text-sm text-gray-300">{{ __('privacy.contact_email', [], $locale) }} <a class="underline" href="mailto:{{ $empresa->email_privacidade }}">{{ $empresa->email_privacidade }}</a></p>
                @endif
                @if ($support?->numero)
                    <p class="text-sm text-gray-300">{{ __('privacy.contact_support', [], $locale) }} {{ $support->numero }}</p>
                @endif
            </section>

            @if ($empresa->url_privacidade)
                <p class="text-sm text-gray-300">{{ __('privacy.full_policy', [], $locale) }} <a class="underline break-all" href="{{ $empresa->url_privacidade }}" rel="noopener">{{ $empresa->url_privacidade }}</a></p>
            @endif

            <p class="text-xs text-gray-500">{{ __('privacy.updated', [], $locale) }}</p>
        </article>
    </main>
</body>
</html>
