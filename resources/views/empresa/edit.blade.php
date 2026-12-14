<x-app-layout>
    <x-slot name="title">{{ __('messages.empresa') }}</x-slot>

    <div class="space-y-6">
        <div class="bg-gray-900/40 border border-gray-800 rounded-2xl p-6">
            <h2 class="text-lg font-semibold text-white mb-4">{{ __('messages.edit_empresa') }}</h2>

            <form action="{{ route('empresa.update') }}" method="POST" enctype="multipart/form-data" class="space-y-5">
                @csrf
                @method('PUT')

                @include('empresa.partials.form', ['empresa' => $empresa])

                <div class="flex justify-end">
                    <button type="submit"
                            class="px-6 py-2.5 bg-green-600 hover:bg-green-500 text-white font-medium rounded-xl transition-colors">
                        {{ __('messages.save') }}
                    </button>
                </div>
            </form>
        </div>

        <div id="vendas" class="bg-gray-900/40 border border-gray-800 rounded-2xl p-6 scroll-mt-6">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.sales_profile') }}</h2>
            <p class="text-sm text-gray-500 mb-4">{{ __('messages.sales_profile_desc') }}</p>
            <livewire:sales-profile :empresa="$empresa" />
        </div>

        <div class="bg-gray-900/40 border border-gray-800 rounded-2xl p-6">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.materials_title') }}</h2>
            <p class="text-sm text-gray-500 mb-4">{{ __('messages.materials_desc') }}</p>
            <livewire:sales-materials :empresa="$empresa" />
        </div>

        <div class="bg-gray-900/40 border border-gray-800 rounded-2xl p-6">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.ai_personality') }}</h2>
            <p class="text-sm text-gray-400 mb-4">{{ __('messages.ai_personality_desc') }}</p>

            @if ($empresa->agent_engine_ativo)
                <div class="mb-4 px-4 py-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-200 text-xs flex flex-wrap items-center justify-between gap-2">
                    <span>O <strong>Motor de Agentes Configuráveis</strong> está ativo para esta empresa. Alterações aqui afetam apenas o bot legado de fallback.</span>
                    <a href="{{ route('platform.studio', ['tab' => 'agentes']) }}" class="px-3 py-1.5 rounded-lg bg-amber-500/20 hover:bg-amber-500/30 text-amber-100 font-medium">
                        Editar Agentes na Plataforma IA →
                    </a>
                </div>
            @endif

            <form action="{{ route('empresa.update') }}" method="POST" class="space-y-4">
                @csrf
                @method('PUT')

                {{-- campos obrigatórios invisíveis para não falhar validação --}}
                <input type="hidden" name="whatsapp" value="{{ $empresa->whatsapp }}">
                <input type="hidden" name="endereco" value="{{ $empresa->endereco }}">
                <input type="hidden" name="cidade" value="{{ $empresa->cidade }}">

                <div>
                    <label for="ai-persona" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.instructions_for_ai') }}</label>
                    <textarea id="ai-persona" name="ai_persona" rows="5"
                              placeholder="Ex: Você é a Ana, atendente da {{ $empresa->nome ?? 'nossa empresa' }}. Seja sempre simpática, responda em português informal, nunca mencione concorrentes e foque em entender o problema do cliente antes de oferecer soluções."
                              class="w-full px-3 py-2.5 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500 transition-colors resize-none">{{ old('ai_persona', $empresa->ai_persona) }}</textarea>
                    @error('ai_persona') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
                    <p class="text-xs text-gray-400 mt-1">{{ __('messages.max_chars_ai') }}</p>
                </div>

                <div class="flex justify-end">
                    <button type="submit"
                            class="px-6 py-2.5 bg-green-600 hover:bg-green-500 text-white font-medium rounded-xl transition-colors">
                        {{ __('messages.save') }}
                    </button>
                </div>
            </form>
        </div>

        <div id="whatsapp" class="bg-gray-900/40 border border-gray-800 rounded-2xl p-6 scroll-mt-6">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.whatsapp_section_title') }}</h2>
            <p class="text-sm text-gray-400 mb-5">{{ __('messages.whatsapp_section_desc') }}</p>
            <livewire:whatsapp-channels :empresa-id="$empresa->id" />
        </div>
    </div>
</x-app-layout>
