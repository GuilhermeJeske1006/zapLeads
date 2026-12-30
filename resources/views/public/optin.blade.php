<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('autonomy.optin_title', ['empresa' => $empresa->nome]) }}</title>
    <x-brand-favicon />
    @vite(['resources/css/app.css'])
    <x-brand-theme />
</head>
<body class="bg-gray-950 text-gray-100 min-h-screen">
    <main class="max-w-md mx-auto px-4 py-10">
        <section class="ui-card space-y-5" aria-labelledby="optin-title">
            <header class="space-y-2">
                @if ($empresa->logo_url)
                    <img src="{{ $empresa->logo_url }}" alt="{{ $empresa->nome }}" class="h-10 max-w-40 object-contain">
                @endif
                <h1 id="optin-title" class="text-xl font-bold text-white">{{ __('autonomy.optin_title', ['empresa' => $empresa->nome]) }}</h1>
                <p class="text-sm text-gray-400">{{ __('autonomy.optin_intro') }}</p>
            </header>

            @if (session('optin_ok'))
                <div class="ui-alert-success" role="status">{{ __('autonomy.optin_done') }}</div>
            @else
                <form method="POST" action="{{ route('optin.store', $empresa->slug) }}" class="space-y-4" novalidate>
                    @csrf
                    <input type="hidden" name="versao" value="{{ config('prospecting.optin_text_version') }}">
                    <div class="hidden" aria-hidden="true">
                        <label for="site">Site</label>
                        <input type="text" id="site" name="site" tabindex="-1" autocomplete="off">
                    </div>

                    @foreach ([['nome', 'optin_name', 'text', 'name', true], ['telefone', 'optin_phone', 'tel', 'tel', true], ['negocio', 'optin_business', 'text', 'organization', false]] as [$field, $label, $type, $autocomplete, $required])
                        <div>
                            <label for="optin-{{ $field }}" class="ui-label">{{ __('autonomy.'.$label) }}</label>
                            <input type="{{ $type }}" id="optin-{{ $field }}" name="{{ $field }}" value="{{ old($field) }}" autocomplete="{{ $autocomplete }}"
                                   class="ui-control" @if ($required) required @endif @if (($errors->keys()[0] ?? null) === $field) autofocus @endif
                                   @error($field) aria-invalid="true" aria-describedby="optin-{{ $field }}-error" @enderror>
                            @error($field) <p id="optin-{{ $field }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @endforeach

                    <div>
                        <label class="flex items-start gap-2 text-sm text-gray-200">
                            <input type="checkbox" name="aceite" value="1" required class="mt-1" @checked(old('aceite')) @if (($errors->keys()[0] ?? null) === 'aceite') autofocus @endif
                                   @error('aceite') aria-invalid="true" aria-describedby="optin-aceite-error" @enderror>
                            <span>{{ $consentText }}</span>
                        </label>
                        @error('aceite') <p id="optin-aceite-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <label class="flex items-start gap-2 text-sm text-gray-300">
                        <input type="checkbox" name="marketing" value="1" class="mt-1" @checked(old('marketing'))>
                        <span>{{ $marketingText }}</span>
                    </label>

                    <button type="submit" class="ui-btn ui-btn-primary w-full">{{ __('autonomy.optin_submit') }}</button>
                    <p class="text-xs text-gray-500">{{ __('autonomy.optin_privacy') }}
                        <a href="{{ route('privacy.show', $empresa->slug) }}" class="underline">{{ __('autonomy.optin_privacy_link') }}</a></p>
                </form>
            @endif
        </section>
    </main>
</body>
</html>
