    <div class="space-y-6">
        <div class="ui-card">
            <h2 class="text-lg font-semibold text-white mb-4">{{ __('messages.edit_empresa') }}</h2>

            <form action="{{ $updateUrl }}" method="POST" enctype="multipart/form-data" class="space-y-5">
                @csrf
                @method('PUT')

                @include('empresa.partials.form', ['empresa' => $empresa])

                <fieldset class="min-w-0 border-t border-gray-800 pt-5 space-y-3" aria-labelledby="privacy-identity-heading">
                    <h3 id="privacy-identity-heading" class="text-base font-semibold text-white">{{ __('messages.privacy_identity_title') }}</h3>
                    <p class="text-sm text-gray-400">{{ __('messages.privacy_identity_help') }}
                        <a href="{{ route('privacy.show', $empresa->slug) }}" target="_blank" rel="noopener" class="underline">{{ __('messages.privacy_identity_view') }}</a></p>
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach (['razao_social' => ['text', 'privacy_identity_name'], 'cnpj' => ['text', 'privacy_identity_cnpj'], 'email_privacidade' => ['email', 'privacy_identity_email'], 'url_privacidade' => ['url', 'privacy_identity_url']] as $field => [$type, $label])
                            <div>
                                <label for="{{ $field }}" class="ui-label">{{ __("messages.$label") }}</label>
                                <input id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" value="{{ old($field, $empresa->{$field}) }}" class="ui-control"
                                       @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
                                @error($field) <p id="{{ $field }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>
                </fieldset>

                <details class="min-w-0 border-t border-gray-800 pt-5" @if ($errors->hasAny(['painel_cor_primaria', 'painel_cor_fundo', 'painel_fonte'])) open @endif>
                    <summary id="panel-appearance" class="cursor-pointer text-base font-semibold text-white">{{ __('messages.panel_appearance') }}</summary>
                    <p class="mt-1 text-sm text-gray-400">{{ __('messages.panel_appearance_help') }}</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-3">
                        @foreach (['painel_cor_primaria' => 'panel_primary', 'painel_cor_fundo' => 'panel_background'] as $field => $label)
                            <div>
                                <label for="{{ $field }}" class="ui-label">{{ __("messages.$label") }}</label>
                                <input id="{{ $field }}" name="{{ $field }}" type="text" maxlength="7"
                                       pattern="#[0-9a-fA-F]{6}" placeholder="#2563eb" spellcheck="false"
                                       value="{{ old($field, $empresa->{$field}) }}" class="ui-control"
                                       @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
                                @error($field) <p id="{{ $field }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                        <div>
                            <label for="painel_fonte" class="ui-label">{{ __('messages.panel_font') }}</label>
                            <select id="painel_fonte" name="painel_fonte" class="ui-control"
                                    @error('painel_fonte') aria-invalid="true" aria-describedby="painel-fonte-error" @enderror>
                                <option value="">{{ __('messages.panel_default_font') }}</option>
                                @foreach (array_keys(\App\Models\Empresa::PANEL_FONTS) as $font)
                                    <option value="{{ $font }}" @selected(old('painel_fonte', $empresa->painel_fonte) === $font)>{{ $font }}</option>
                                @endforeach
                            </select>
                            @error('painel_fonte') <p id="painel-fonte-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </details>

                @php
                    $hasCustomAnthropicKey = $empresa->hasCustomAnthropicApiKey();
                    $hasFallbackAnthropicKey = app(\App\Services\Anthropic\AnthropicKeyResolver::class)->fallbackKey() !== null;
                @endphp
                <fieldset class="min-w-0 border-t border-gray-800 pt-5 space-y-3" aria-labelledby="anthropic-api-key-heading">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 id="anthropic-api-key-heading" class="text-base font-semibold text-white">{{ __('messages.anthropic_key_title') }}</h3>
                        @if ($hasCustomAnthropicKey)
                            <span style="white-space: normal; overflow-wrap: anywhere" class="ui-badge ui-badge-green font-mono">{{ __('messages.anthropic_key_status_custom', ['masked' => $empresa->maskedAnthropicApiKey()]) }}</span>
                        @elseif ($hasFallbackAnthropicKey)
                            <span style="white-space: normal; overflow-wrap: anywhere" class="ui-badge ui-badge-neutral">{{ __('messages.anthropic_key_status_fallback') }}</span>
                        @else
                            <span style="white-space: normal; overflow-wrap: anywhere" class="ui-badge ui-badge-amber">{{ __('messages.anthropic_key_status_none') }}</span>
                        @endif
                    </div>
                    <p class="text-sm text-gray-400">{{ __('messages.anthropic_key_help') }}</p>
                    <div>
                        <label for="anthropic_api_key" class="ui-label">{{ __('messages.anthropic_key_label') }}</label>
                        <input id="anthropic_api_key" name="anthropic_api_key" type="password"
                               autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" spellcheck="false"
                               placeholder="sk-ant-..." value="" class="ui-control"
                               @error('anthropic_api_key') aria-invalid="true" aria-describedby="anthropic-api-key-error" @enderror>
                        @if ($hasCustomAnthropicKey)
                            <p class="mt-1 text-xs text-gray-400">{{ __('messages.anthropic_key_keep_hint') }}</p>
                        @endif
                        @error('anthropic_api_key') <p id="anthropic-api-key-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    @if ($hasCustomAnthropicKey)
                        <label class="inline-flex items-center gap-2 text-xs text-gray-300 cursor-pointer">
                            <input type="checkbox" name="clear_anthropic_api_key" value="1">
                            <span>{{ __('messages.anthropic_key_clear') }}</span>
                        </label>
                    @endif
                </fieldset>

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
            {{-- By class: the tag name resolves to "WhatsappChannels", which only loads on case-insensitive filesystems. --}}
            @livewire(\App\Livewire\WhatsAppChannels::class, ['empresaId' => $empresa->id])
        </div>
    </div>
