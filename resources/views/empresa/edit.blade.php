<x-app-layout>
    <x-slot name="title">{{ __('messages.empresa') }}</x-slot>

    <div class="space-y-6">
        <div class="ui-card">
            <h2 class="text-lg font-semibold text-white mb-4">{{ __('messages.edit_empresa') }}</h2>

            <form action="{{ route('empresa.update') }}" method="POST" enctype="multipart/form-data" class="space-y-5">
                @csrf
                @method('PUT')

                @include('empresa.partials.form', ['empresa' => $empresa])

                <div class="flex justify-end">
                    <button type="submit"
                            class="ui-btn ui-btn-primary">
                        {{ __('messages.save') }}
                    </button>
                </div>
            </form>
        </div>

        <div id="vendas" class="ui-card scroll-mt-6">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.sales_profile') }}</h2>
            <p class="text-sm text-gray-500 mb-4">{{ __('messages.sales_profile_desc') }}</p>
            <livewire:sales-profile :empresa="$empresa" />
        </div>

        <div class="ui-card">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.materials_title') }}</h2>
            <p class="text-sm text-gray-500 mb-4">{{ __('messages.materials_desc') }}</p>
            <livewire:sales-materials :empresa="$empresa" />
        </div>

        <div id="whatsapp" class="ui-card scroll-mt-6">
            <h2 class="text-lg font-semibold text-white mb-1">{{ __('messages.whatsapp_section_title') }}</h2>
            <p class="text-sm text-gray-400 mb-5">{{ __('messages.whatsapp_section_desc') }}</p>
            <livewire:whatsapp-channels :empresa-id="$empresa->id" />
        </div>
    </div>
</x-app-layout>
