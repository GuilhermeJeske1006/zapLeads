@php
    $empresa = $empresa ?? null;
    $requireContactDetails = $requireContactDetails ?? true;
@endphp

<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <div class="md:col-span-2">
        <label for="empresa-nome" class="ui-label">{{ __('messages.name') }}</label>
        <input id="empresa-nome" name="nome" type="text" value="{{ old('nome', $empresa?->nome) }}" autocomplete="organization"
               class="ui-control" @error('nome') aria-invalid="true" aria-describedby="empresa-nome-error" @enderror>
        @error('nome') <p id="empresa-nome-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div
        x-data="{
            open: false,
            country: 'BR',
            countries: {
                BR: { code: '55', flag: '🇧🇷', label: 'Brasil',    dddLen: 2, numLen: 9, split: 5 },
                AR: { code: '54', flag: '🇦🇷', label: 'Argentina', dddLen: 2, numLen: 8, split: 4 }
            },
            get cfg() { return this.countries[this.country]; },
            format(val) {
                let digits = val.replace(/\D/g, '');
                if (digits.startsWith(this.cfg.code)) digits = digits.substring(this.cfg.code.length);
                digits = digits.substring(0, this.cfg.dddLen + this.cfg.numLen);
                if (!digits) return '';
                // 8-digit numbers (landline, old format) split 4-4.
                const split = digits.length - this.cfg.dddLen <= 8 ? 4 : this.cfg.split;
                let r = '+' + this.cfg.code;
                r += ' (' + digits.substring(0, Math.min(this.cfg.dddLen, digits.length));
                if (digits.length > this.cfg.dddLen) {
                    r += ') ' + digits.substring(this.cfg.dddLen, this.cfg.dddLen + split);
                    if (digits.length > this.cfg.dddLen + split)
                        r += '-' + digits.substring(this.cfg.dddLen + split);
                }
                return r;
            },
            selectCountry(key) {
                this.country = key;
                this.open = false;
                this.$nextTick(() => { this.$refs.wpp.value = this.format(this.$refs.wpp.value); });
            },
            init() {
                const saved = @js((string) old('whatsapp', $empresa?->whatsapp));
                const digits = saved.replace(/\D/g, '');
                if (digits.startsWith('54')) this.country = 'AR';
                this.$nextTick(() => { this.$refs.wpp.value = this.format(saved || this.$refs.wpp.value); });
            }
        }"
        @click.outside="open = false"
        class="relative"
    >
        <label for="empresa-whatsapp" class="ui-label">{{ __('WhatsApp público da loja') }}@if ($requireContactDetails)<span class="ui-required" aria-hidden="true">*</span>@endif</label>

        <div class="flex">
            {{-- Country button --}}
            <button
                type="button"
                @click="open = !open"
                class="ui-btn ui-btn-secondary flex gap-1.5 shrink-0 rounded-l-xl"
            >
                <span x-text="cfg.flag"></span>
                <span class="text-gray-400 text-xs" x-text="'+' + cfg.code"></span>
                <svg class="w-3 h-3 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                </svg>
            </button>

            {{-- Dropdown --}}
            <div
                x-show="open"
                x-transition:enter="transition ease-out duration-100"
                x-transition:enter-start="opacity-0 scale-95"
                x-transition:enter-end="opacity-100 scale-100"
                x-transition:leave="transition ease-in duration-75"
                x-transition:leave-start="opacity-100 scale-100"
                x-transition:leave-end="opacity-0 scale-95"
                class="absolute top-full left-0 mt-1 bg-gray-800 border border-gray-700 rounded-lg shadow-xl z-20 min-w-44"
            >
                <template x-for="(c, key) in countries" :key="key">
                    <button
                        type="button"
                        @click="selectCountry(key)"
                        class="flex items-center gap-2 w-full px-3 py-2.5 text-sm text-gray-200 hover:bg-gray-700 first:rounded-t-lg last:rounded-b-lg transition-colors"
                        :class="{'bg-gray-700/60': country === key }"
                    >
                        <span x-text="c.flag"></span>
                        <span x-text="c.label"></span>
                        <span class="text-gray-500 text-xs ml-auto" x-text="'+' + c.code"></span>
                    </button>
                </template>
            </div>

            {{-- Input --}}
            <input
                id="empresa-whatsapp"
                x-ref="wpp"
                name="whatsapp"
                x-on:input="$event.target.value = format($event.target.value)"
                type="tel"
                @required($requireContactDetails)
                autocomplete="tel"
                :placeholder="'+' + cfg.code + ' (11) ' + (cfg.numLen === 9 ? '99999-9999' : '9999-9999')"
                class="flex-1 min-w-0 bg-gray-800 border border-gray-700 rounded-r-xl px-4 py-2.5 text-sm text-gray-200 placeholder-gray-500 transition-colors" @error('whatsapp') aria-invalid="true" aria-describedby="empresa-whatsapp-error" @enderror>
        </div>

        @error('whatsapp') <p id="empresa-whatsapp-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="empresa-cidade" class="ui-label">{{ __('messages.city') }}@if ($requireContactDetails)<span class="ui-required" aria-hidden="true">*</span>@endif</label>
        <input id="empresa-cidade" name="cidade" type="text" @required($requireContactDetails) value="{{ old('cidade', $empresa?->cidade) }}" autocomplete="address-level2"
               class="ui-control" @error('cidade') aria-invalid="true" aria-describedby="empresa-cidade-error" @enderror>
        @error('cidade') <p id="empresa-cidade-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <details class="md:col-span-2" @if ($errors->hasAny(['endereco', 'latitude', 'longitude', 'raio_atendimento'])) open @endif>
        <summary class="cursor-pointer text-sm font-medium text-gray-300">{{ __('messages.company_location') }}</summary>
        <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="md:col-span-2">
                <label for="empresa-endereco" class="ui-label">{{ __('messages.address') }}</label>
                <input id="empresa-endereco" name="endereco" type="text" value="{{ old('endereco', $empresa?->endereco) }}" autocomplete="street-address"
                       class="ui-control" @error('endereco') aria-invalid="true" aria-describedby="empresa-endereco-error" @enderror>
                @error('endereco') <p id="empresa-endereco-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="lat-input" class="ui-label">{{ __('messages.latitude') }}</label>
                <input name="latitude" type="number" step="any" value="{{ old('latitude', $empresa?->latitude) }}"
                       id="lat-input" autocomplete="off"
                       class="ui-control" @error('latitude') aria-invalid="true" aria-describedby="lat-input-error" @enderror>
                @error('latitude') <p id="lat-input-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="lon-input" class="ui-label">{{ __('messages.longitude') }}</label>
                <input name="longitude" type="number" step="any" value="{{ old('longitude', $empresa?->longitude) }}"
                       id="lon-input" autocomplete="off"
                       class="ui-control" @error('longitude') aria-invalid="true" aria-describedby="lon-input-error" @enderror>
                @error('longitude') <p id="lon-input-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div class="md:col-span-2">
                <button type="button" onclick="getMyLocation()"
                        class="ui-btn ui-btn-sm ui-btn-secondary">
                    📍 {{ __('messages.use_my_location') }}
                </button>
            </div>

            <div>
                <label for="empresa-raio" class="ui-label">{{ __('messages.service_radius') }} (km)</label>
                <input id="empresa-raio" name="raio_atendimento" type="number" min="1" max="500" autocomplete="off"
                       value="{{ old('raio_atendimento', $empresa?->raio_atendimento ?? 10) }}"
                       class="ui-control" @error('raio_atendimento') aria-invalid="true" aria-describedby="empresa-raio-error" @enderror>
                @error('raio_atendimento') <p id="empresa-raio-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>
        </div>
    </details>

    <div>
        <label for="empresa-slug" class="ui-label">{{ __('messages.slug') }}</label>
        <input id="empresa-slug" name="slug" type="text" value="{{ old('slug', $empresa?->slug) }}"
               placeholder="minha-empresa…" spellcheck="false" autocomplete="off"
               class="ui-control" @error('slug') aria-invalid="true" aria-describedby="empresa-slug-error" @enderror>
        @error('slug') <p id="empresa-slug-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div class="md:col-span-2">
        <label class="ui-label">{{ __('messages.logo') }}</label>
        <div x-data="{ preview: null, hasLogo: {{ $empresa?->logo ? 'true' : 'false' }} }"
             class="flex flex-col sm:flex-row sm:items-center gap-4">
            <div class="shrink-0 w-20 h-20 rounded-xl overflow-hidden bg-gray-800 border border-gray-700 flex items-center justify-center">
                <img x-show="preview || hasLogo"
                     :src="preview || '{{ $empresa?->logo_url ?? '' }}'"
                     alt="Logo"
                     class="w-full h-full object-cover"
                     @if(!$empresa?->logo) style="display:none" @endif>
                <svg x-show="!preview && !hasLogo"
                     class="w-8 h-8 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                     @if($empresa?->logo) style="display:none" @endif>
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                          d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                </svg>
            </div>
            <label class="w-full sm:flex-1 flex flex-col items-center justify-center h-20 px-3 text-center border-2 border-dashed border-gray-700 hover:border-green-600/50 rounded-xl cursor-pointer bg-gray-800/50 hover:bg-gray-800 transition-colors group">
                <div class="flex items-center gap-2 text-gray-400 group-hover:text-gray-300 transition-colors">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                    </svg>
                    <span x-show="!preview && !hasLogo" class="text-sm">{{ __('messages.upload_logo') }}</span>
                    <span x-show="preview || hasLogo" class="text-sm" @if(!$empresa?->logo) style="display:none" @endif>{{ __('messages.change_logo') }}</span>
                </div>
                <p class="text-xs text-gray-500 mt-1">{{ __('PNG, JPG, WebP — max 2MB') }}</p>
                <input name="logo" type="file" accept="image/*" class="hidden"
                       @change="preview = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : null; hasLogo = true">
            </label>
        </div>
    </div>
</div>

<script>
function getMyLocation() {
    if (!navigator.geolocation) return;
    navigator.geolocation.getCurrentPosition(pos => {
        document.getElementById('lat-input').value = pos.coords.latitude.toFixed(7);
        document.getElementById('lon-input').value = pos.coords.longitude.toFixed(7);
    });
}
</script>

