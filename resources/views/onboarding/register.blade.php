<x-onboarding-layout :step="1">
    <div class="grid grid-cols-1 lg:grid-cols-2 shadow-2xl rounded-2xl overflow-hidden">

        {{-- Left: form --}}
        <div class="ui-card lg:border-r-0 lg:rounded-r-none p-10">
            <div class="mb-8">
                <h1 class="text-2xl font-bold text-white mb-2">{{ __('messages.register_title') }}</h1>
                <p class="text-gray-400 text-sm">{{ __('messages.register_subtitle', ['app' => app(\App\Services\WhiteLabel\BrandContext::class)->name()]) }}</p>
            </div>

            <form method="POST" action="{{ route('register') }}" class="space-y-5">
                @csrf

                <div>
                    <x-input-label for="name" :value="__('Name')" />
                    <x-text-input id="name" class="block mt-1.5 w-full" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />
                    <x-input-error :messages="$errors->get('name')" class="mt-1.5" />
                </div>

                <div>
                    <x-input-label for="email" :value="__('Email')" />
                    <x-text-input id="email" class="block mt-1.5 w-full" type="email" name="email" :value="old('email')" required autocomplete="username" />
                    <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <x-input-label for="password" :value="__('Password')" />
                        <x-text-input id="password" class="block mt-1.5 w-full" type="password" name="password" required autocomplete="new-password" />
                        <x-input-error :messages="$errors->get('password')" class="mt-1.5" />
                    </div>

                    <div>
                        <x-input-label for="password_confirmation" :value="__('Confirm Password')" />
                        <x-text-input id="password_confirmation" class="block mt-1.5 w-full" type="password" name="password_confirmation" required autocomplete="new-password" />
                        <x-input-error :messages="$errors->get('password_confirmation')" class="mt-1.5" />
                    </div>
                </div>

                <x-primary-button class="w-full justify-center py-3 text-sm">
                    {{ __('Criar conta →') }}
                </x-primary-button>

                <p class="text-center text-sm text-gray-400">
                    {{ __('messages.already_registered') }}
                    <a href="{{ route('login') }}" class="text-green-400 hover:text-green-300 font-medium transition-colors">
                        {{ __('Log in') }}
                    </a>
                </p>
            </form>
        </div>

        {{-- Right: benefits panel --}}
        <div class="hidden lg:flex flex-col justify-center bg-gray-900/70 border border-gray-800 rounded-r-2xl p-10">
            <div class="mb-8">
                <h3 class="text-xl font-bold text-white mb-2">{{ __('Tudo que você precisa para vender mais') }}</h3>
                <p class="text-gray-400 text-sm">{{ __('Agentes de IA, automação WhatsApp e catálogo — tudo integrado.') }}</p>
            </div>

            <ul class="space-y-4">
                <li class="flex items-start gap-3.5 rounded-xl border border-gray-800/80 bg-gray-950/40 p-3.5">
                    <div class="w-9 h-9 bg-green-600/15 border border-green-500/20 rounded-lg flex items-center justify-center shrink-0 mt-0.5">
                        <svg class="w-4 h-4 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V7a2 2 0 00-1-1l-7-4a2 2 0 00-2 0L3 6a2 2 0 00-1 1v6a2 2 0 001 1l7 4a2 2 0 002 0l7-4a2 2 0 001-1zM3 7l9 5 9-5M12 22V12"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">{{ __('Catálogo digital') }}</p>
                        <p class="text-xs text-gray-400 mt-0.5">{{ __('Link único para seus produtos com fotos e preços') }}</p>
                    </div>
                </li>
                <li class="flex items-start gap-3.5 rounded-xl border border-gray-800/80 bg-gray-950/40 p-3.5">
                    <div class="w-9 h-9 bg-green-600/15 border border-green-500/20 rounded-lg flex items-center justify-center shrink-0 mt-0.5">
                        <svg class="w-4 h-4 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">{{ __('WhatsApp integrado') }}</p>
                        <p class="text-xs text-gray-400 mt-0.5">{{ __('Receba pedidos direto no WhatsApp, com histórico completo') }}</p>
                    </div>
                </li>
                <li class="flex items-start gap-3.5 rounded-xl border border-gray-800/80 bg-gray-950/40 p-3.5">
                    <div class="w-9 h-9 bg-green-600/15 border border-green-500/20 rounded-lg flex items-center justify-center shrink-0 mt-0.5">
                        <svg class="w-4 h-4 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">{{ __('IA para leads') }}</p>
                        <p class="text-xs text-gray-400 mt-0.5">{{ __('Score automático e respostas inteligentes para cada cliente') }}</p>
                    </div>
                </li>
                <li class="flex items-start gap-3.5 rounded-xl border border-gray-800/80 bg-gray-950/40 p-3.5">
                    <div class="w-9 h-9 bg-green-600/15 border border-green-500/20 rounded-lg flex items-center justify-center shrink-0 mt-0.5">
                        <svg class="w-4 h-4 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">{{ __('Prospecção geográfica') }}</p>
                        <p class="text-xs text-gray-400 mt-0.5">{{ __('Encontre clientes na sua região diretamente no mapa') }}</p>
                    </div>
                </li>
            </ul>

        </div>

    </div>
</x-onboarding-layout>
