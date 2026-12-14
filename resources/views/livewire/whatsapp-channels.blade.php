<div class="space-y-5">
    @php
        // Why a number dropped, in words; reasons it reconnects from on its own read as "instability".
        $reasonLabel = function (?string $reason): ?string {
            if (!$reason) {
                return null;
            }
            $key = 'messages.whatsapp_reason_' . $reason;

            return __($key) !== $key ? __($key) : __('messages.whatsapp_reason_other');
        };
    @endphp

    {{-- Flash messages --}}
    @if (session('success'))
        <div role="status" class="bg-green-900/50 border border-green-700 text-green-300 rounded-lg px-4 py-3 text-sm flex items-start gap-2">
            <svg class="w-4 h-4 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
            {{ session('success') }}
        </div>
    @endif
    @if (session('error'))
        <div role="alert" class="bg-red-900/50 border border-red-700 text-red-300 rounded-lg px-4 py-3 text-sm flex items-start gap-2">
            <svg class="w-4 h-4 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M12 4a8 8 0 100 16A8 8 0 0012 4z"/></svg>
            {{ session('error') }}
        </div>
    @endif

    {{-- ── VÍNCULO EM ANDAMENTO (QR / código) ── --}}
    @if ($linking)
        <div class="border border-green-800/60 rounded-xl p-5 bg-green-950/20"
             @if ($linkState === 'waiting') wire:poll.3s="refreshLink" @endif>
            <div class="flex items-start justify-between gap-4 mb-4">
                <div>
                    <h3 class="font-semibold text-white">{{ __('messages.whatsapp_connect_scan_title') }}</h3>
                    <p class="text-xs text-gray-400 mt-0.5">{{ $linking->nome }}</p>
                </div>
                <button type="button" wire:click="fecharVinculo"
                    class="text-sm text-gray-400 hover:text-gray-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-green-500 rounded">
                    {{ __('messages.whatsapp_connect_close') }}
                </button>
            </div>

            <div aria-live="polite">
                @if ($linkState === 'expired' || $linkState === 'lost')
                    <p class="text-sm text-amber-300 mb-3">
                        {{ $linkState === 'expired'
                            ? __('messages.whatsapp_connect_expired')
                            : __('messages.whatsapp_connect_lost', ['reason' => $reasonLabel($linking->disconnect_reason ?? 'other')]) }}
                    </p>
                    <button type="button" wire:click="gerarNovoQr" wire:loading.attr="disabled"
                        class="px-4 py-2.5 bg-green-600 hover:bg-green-500 disabled:opacity-50 text-white text-sm font-medium rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-300">
                        {{ __('messages.whatsapp_connect_new_qr') }}
                    </button>
                @elseif ($pairingCode)
                    <p class="text-sm text-gray-300 mb-3">{{ __('messages.whatsapp_connect_code_steps') }}</p>
                    <p class="font-mono text-3xl tracking-[0.3em] text-white select-all">{{ $pairingCode }}</p>
                    <p class="text-xs text-gray-400 mt-2">{{ __('messages.whatsapp_connect_code_expires') }}</p>
                @elseif ($qrCodeUrl)
                    <div class="flex flex-col sm:flex-row gap-5 items-start">
                        <img src="{{ $qrCodeUrl }}" alt="{{ __('messages.whatsapp_connect_qr_alt') }}"
                             class="w-56 h-56 rounded-lg bg-white p-2 shrink-0">
                        <div class="space-y-4 text-sm">
                            <p class="text-gray-300">{{ __('messages.whatsapp_connect_scan_steps') }}</p>

                            <form wire:submit="pedirCodigo" class="space-y-2">
                                <label for="pairing-phone-link" class="block text-xs font-medium text-gray-400">{{ __('messages.whatsapp_connect_use_code') }}</label>
                                <div class="flex gap-2">
                                    <input id="pairing-phone-link" wire:model="pairingPhone" type="tel" inputmode="tel" placeholder="(47) 99999-0000"
                                        class="flex-1 min-w-0 bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                                    <button type="submit"
                                        class="px-3 py-2 bg-gray-700 hover:bg-gray-600 text-white text-sm rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-500">
                                        {{ __('messages.whatsapp_connect_submit_code') }}
                                    </button>
                                </div>
                                @error('pairingPhone') <span class="text-red-400 text-xs block">{{ $message }}</span> @enderror
                            </form>
                        </div>
                    </div>
                @else
                    <p class="flex items-center gap-2 text-sm text-gray-300">
                        <svg class="w-4 h-4 animate-spin text-green-400" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                        {{ $pairingPending ? __('messages.whatsapp_connect_code_wait') : __('messages.whatsapp_connect_starting') }}
                    </p>
                @endif
            </div>
        </div>
    @endif

    {{-- ── CONECTAR / EDITAR ── --}}
    @if ($showForm)
        <div class="border border-gray-700 rounded-xl p-5 bg-gray-800/40">
            <h3 class="font-semibold text-white mb-1">{{ $editingId ? __('messages.whatsapp_edit_title') : __('messages.whatsapp_connect_title') }}</h3>
            @unless ($editingId)
                <p class="text-sm text-gray-400 mb-4">{{ __('messages.whatsapp_connect_intro') }}</p>
            @endunless

            <form wire:submit="{{ $editingId ? 'salvar' : 'conectar' }}" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="channel-name" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.channel_name') }}</label>
                        <input id="channel-name" wire:model="nome" type="text" maxlength="100" placeholder="{{ __('messages.whatsapp_connect_name_hint') }}"
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500 transition-colors">
                        @error('nome') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="channel-daily-limit" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.daily_prospecting_limit') }}</label>
                        <input id="channel-daily-limit" wire:model="limiteDiario" type="number" min="1" max="1000"
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500 transition-colors">
                        <p class="text-xs text-gray-400 mt-1">{{ __('messages.daily_prospecting_limit_hint') }}</p>
                        @error('limiteDiario') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                </div>

                <label class="flex items-center gap-2 text-sm text-gray-400 cursor-pointer">
                    <input wire:model="isDefault" type="checkbox" class="rounded border-gray-600 bg-gray-800 text-green-500 focus:ring-green-500">
                    {{ __('messages.channel_default') }}
                </label>

                @unless ($editingId)
                    <div>
                        <label class="flex items-center gap-2 text-sm text-gray-400 cursor-pointer">
                            <input wire:model.live="usePairingCode" type="checkbox" class="rounded border-gray-600 bg-gray-800 text-green-500 focus:ring-green-500">
                            {{ __('messages.whatsapp_connect_use_code') }}
                        </label>
                        @if ($usePairingCode)
                            <div class="mt-3 max-w-xs">
                                <label for="pairing-phone" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.whatsapp_connect_pairing_phone') }}</label>
                                <input id="pairing-phone" wire:model="pairingPhone" type="tel" inputmode="tel" placeholder="(47) 99999-0000"
                                    class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500 transition-colors">
                                @error('pairingPhone') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                            </div>
                        @endif
                    </div>
                @endunless

                <div class="flex gap-2">
                    <button type="submit" wire:loading.attr="disabled"
                        class="px-5 py-2.5 bg-green-600 hover:bg-green-500 disabled:opacity-50 text-white text-sm font-medium rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-300">
                        {{ $editingId ? __('messages.whatsapp_save') : ($usePairingCode ? __('messages.whatsapp_connect_submit_code') : __('messages.whatsapp_connect_submit')) }}
                    </button>
                    <button type="button" wire:click="cancelar"
                        class="px-5 py-2.5 bg-gray-700 hover:bg-gray-600 text-white text-sm rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">
                        {{ __('messages.whatsapp_cancel') }}
                    </button>
                </div>
            </form>
        </div>
    @elseif ($showCloudForm)
        <div class="border border-blue-700/50 rounded-xl p-5 bg-gray-800/40">
            <h3 class="font-semibold text-white mb-1">Conectar WhatsApp Cloud API (Oficial Meta)</h3>
            <p class="text-xs text-gray-400 mb-4">
                Independente do WuzAPI — não migra números existentes. Configure o webhook em <code class="text-gray-300">/webhook/whatsapp-cloud</code>.
            </p>
            <form wire:submit="conectarCloud" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="cloud-name" class="block text-xs font-medium text-gray-400 mb-1.5">Nome do canal</label>
                        <input id="cloud-name" wire:model="nome" type="text" maxlength="100" placeholder="Ex.: Atendimento Oficial"
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                        @error('nome') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="cloud-numero" class="block text-xs font-medium text-gray-400 mb-1.5">Número (E.164)</label>
                        <input id="cloud-numero" wire:model="cloudNumero" type="tel" placeholder="+5511999990000"
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                        @error('cloudNumero') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="cloud-phone-id" class="block text-xs font-medium text-gray-400 mb-1.5">Phone Number ID (Meta)</label>
                        <input id="cloud-phone-id" wire:model="cloudPhoneNumberId" type="text" placeholder="Ex.: 104258972341098"
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                        @error('cloudPhoneNumberId') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="cloud-limit" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.daily_prospecting_limit') }}</label>
                        <input id="cloud-limit" wire:model="limiteDiario" type="number" min="1" max="1000"
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                    </div>
                    <div class="sm:col-span-2">
                        <label for="cloud-token" class="block text-xs font-medium text-gray-400 mb-1.5">Access Token permanente (armazenado criptografado)</label>
                        <input id="cloud-token" wire:model="cloudAccessToken" type="password" placeholder="EAA..."
                            class="w-full bg-gray-800 border border-gray-700 text-white rounded-lg px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-green-500">
                        @error('cloudAccessToken') <span class="text-red-400 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                </div>
                <label class="flex items-center gap-2 text-sm text-gray-400 cursor-pointer">
                    <input wire:model="isDefault" type="checkbox" class="rounded border-gray-600 bg-gray-800 text-green-500 focus:ring-green-500">
                    {{ __('messages.channel_default') }}
                </label>
                <div class="flex gap-2">
                    <button type="submit" wire:loading.attr="disabled"
                        class="px-5 py-2.5 bg-green-600 hover:bg-green-500 disabled:opacity-50 text-white text-sm font-medium rounded-lg transition-colors">
                        Salvar Canal Cloud API
                    </button>
                    <button type="button" wire:click="cancelar"
                        class="px-5 py-2.5 bg-gray-700 hover:bg-gray-600 text-white text-sm rounded-lg transition-colors">
                        {{ __('messages.whatsapp_cancel') }}
                    </button>
                </div>
            </form>
        </div>
    @elseif (!$linking)
        <div class="flex flex-col sm:flex-row sm:items-center gap-3 justify-between">
            <p class="text-sm text-gray-400 max-w-xl">{{ __('messages.whatsapp_connect_intro') }}</p>
            <div class="flex flex-wrap gap-2 shrink-0">
                <button type="button" wire:click="abrirConexao"
                    class="px-4 py-2.5 bg-green-600 hover:bg-green-500 text-white text-sm font-medium rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-300">
                    {{ __('messages.whatsapp_connect_button') }}
                </button>
                <button type="button" wire:click="abrirConexaoCloud"
                    class="px-4 py-2.5 bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700 text-sm font-medium rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-300">
                    API Oficial (Cloud)
                </button>
            </div>
        </div>
    @endif

    {{-- ── LISTA DE CANAIS ── --}}
    @if ($channels->isNotEmpty())
        <div class="border-t border-gray-800 pt-5 space-y-3">
            <h4 class="text-sm font-medium text-gray-300">{{ __('messages.whatsapp_channels_list') }}</h4>

            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left text-gray-300">
                    <thead>
                        <tr class="text-gray-500 border-b border-gray-800 text-xs uppercase">
                            <th class="pb-2 pr-4">{{ __('messages.whatsapp_col_name') }}</th>
                            <th class="pb-2 pr-4">{{ __('messages.whatsapp_col_number') }}</th>
                            <th class="pb-2 pr-4">{{ __('messages.whatsapp_col_status') }}</th>
                            <th class="pb-2"><span class="sr-only">{{ __('messages.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-800">
                        @foreach ($channels as $channel)
                            @php
                                $isCloud = $channel->provider === \App\Models\WhatsAppChannel::PROVIDER_CLOUD;
                                $legacy = !$isCloud && $channel->provider !== \App\Models\WhatsAppChannel::PROVIDER_WUZAPI;
                                $status = $channel->status ?: 'unknown';
                                $statusClass = match ($status) {
                                    'ready'                                       => 'bg-green-900/40 text-green-300 border-green-800',
                                    'qr_ready', 'initializing', 'authenticating' => 'bg-blue-900/40 text-blue-300 border-blue-800',
                                    'disconnected', 'failed'                      => 'bg-red-900/40 text-red-300 border-red-800',
                                    default                                       => 'bg-gray-800 text-gray-300 border-gray-700',
                                };
                                $reason = $reasonLabel($channel->disconnect_reason);
                            @endphp
                            <tr class="hover:bg-gray-800/30 align-top">
                                <td class="py-2.5 pr-4">
                                    <span class="font-medium text-white">{{ $channel->nome }}</span>
                                    @if ($channel->is_default && !$legacy)
                                        <span class="ml-2 inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-green-900/50 text-green-400 border border-green-800">{{ __('messages.whatsapp_default_badge') }}</span>
                                    @endif
                                </td>
                                <td class="py-2.5 pr-4 text-xs text-gray-400">
                                    @if ($channel->numero)
                                        <span class="font-mono whitespace-nowrap">{{ \App\Support\Phone::display($channel->numero, $country) }}</span>
                                    @else
                                        <span class="italic">{{ __('messages.whatsapp_number_pending') }}</span>
                                    @endif
                                    <span class="block text-gray-400">{{ __('messages.daily_limit_short', ['limit' => $channel->limite_diario_prospeccao]) }}</span>
                                </td>
                                <td class="py-2.5 pr-4">
                                    @if ($legacy)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded border text-xs bg-gray-800 text-gray-400 border-gray-700"
                                              title="{{ __('messages.whatsapp_legacy_hint') }}">{{ __('messages.whatsapp_legacy') }}</span>
                                        <span class="block mt-1 text-xs text-gray-500 max-w-xs">{{ __('messages.whatsapp_legacy_hint') }}</span>
                                    @elseif ($isCloud)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded border text-xs bg-blue-900/40 text-blue-300 border-blue-800">Cloud API Oficial</span>
                                    @else
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded border text-xs {{ $statusClass }}">{{ __('messages.whatsapp_status_' . $status) }}</span>
                                        @if ($reason && $status !== 'ready')
                                            <span class="block mt-1 text-xs text-gray-400 max-w-xs">{{ $reason }}</span>
                                        @endif
                                    @endif

                                    @if ($channel->isProspectingPaused())
                                        <div class="mt-1.5 text-xs text-amber-300">
                                            {{ __('messages.channel_prospecting_paused', ['motivo' => __('messages.channel_pause_reason_' . $channel->pausa_motivo)]) }}
                                            <button wire:click="retomarProspeccao({{ $channel->id }})"
                                                wire:confirm="{{ __('messages.channel_resume_confirm') }}"
                                                class="block mt-0.5 underline hover:text-amber-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-300 rounded">
                                                {{ __('messages.channel_resume') }}
                                            </button>
                                        </div>
                                    @endif

                                    @unless ($legacy)
                                        <button wire:click="toggleAtivo({{ $channel->id }})"
                                            class="mt-1.5 inline-flex items-center px-2 py-0.5 rounded text-xs font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-500
                                                {{ $channel->ativo ? 'bg-green-900/40 text-green-400 hover:bg-green-900/60' : 'bg-gray-700 text-gray-400 hover:bg-gray-600' }}">
                                            {{ $channel->ativo ? __('messages.whatsapp_active') : __('messages.whatsapp_inactive') }}
                                        </button>
                                    @endunless
                                </td>
                                <td class="py-2.5">
                                    <div class="flex flex-wrap items-center gap-3 justify-end">
                                        @unless ($legacy)
                                            @if (!$channel->is_default)
                                                <button wire:click="setDefault({{ $channel->id }})"
                                                    class="text-xs text-gray-400 hover:text-green-400 transition-colors focus:outline-none focus-visible:underline">
                                                    {{ __('messages.whatsapp_set_default') }}
                                                </button>
                                            @endif
                                            <button wire:click="editar({{ $channel->id }})"
                                                class="text-xs text-gray-400 hover:text-blue-400 transition-colors focus:outline-none focus-visible:underline">
                                                {{ __('messages.whatsapp_edit') }}
                                            </button>
                                            @if (!$isCloud)
                                                @if ($status === 'ready')
                                                    <button wire:click="desconectar({{ $channel->id }})"
                                                        wire:confirm="{{ __('messages.whatsapp_disconnect_confirm') }}"
                                                        class="text-xs text-gray-400 hover:text-amber-400 transition-colors focus:outline-none focus-visible:underline">
                                                        {{ __('messages.whatsapp_disconnect') }}
                                                    </button>
                                                @else
                                                    <button wire:click="reconectar({{ $channel->id }})"
                                                        class="text-xs text-green-500 hover:text-green-400 transition-colors focus:outline-none focus-visible:underline">
                                                        {{ __('messages.whatsapp_reconnect') }}
                                                    </button>
                                                @endif
                                            @endif
                                        @endunless
                                        <button wire:click="remover({{ $channel->id }})"
                                            wire:confirm="{{ __('messages.whatsapp_remove_confirm') }}"
                                            class="text-xs text-gray-400 hover:text-red-400 transition-colors focus:outline-none focus-visible:underline">
                                            {{ __('messages.whatsapp_remove') }}
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @elseif (!$showForm && !$linking)
        <p class="text-xs text-gray-500 text-center py-2">{{ __('messages.whatsapp_no_channels') }}</p>
    @endif

</div>
