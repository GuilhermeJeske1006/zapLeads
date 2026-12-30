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
        <div role="status" class="ui-alert ui-alert-success flex items-start gap-2">
            <svg class="w-4 h-4 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
            {{ session('success') }}
        </div>
    @endif
    @if (session('error'))
        <div role="alert" class="ui-alert ui-alert-error flex items-start gap-2">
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
                    class="text-sm text-gray-400 hover:text-gray-200 rounded">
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
                        class="ui-btn ui-btn-primary">
                        {{ __('messages.whatsapp_connect_new_qr') }}
                    </button>
                @elseif ($pairingCode)
                    <p class="text-sm text-gray-300 mb-3">{{ __('messages.whatsapp_connect_code_steps') }}</p>
                    <p class="font-mono text-3xl tracking-[0.3em] text-white select-all">{{ $pairingCode }}</p>
                    <p class="text-xs text-gray-400 mt-2">{{ __('messages.whatsapp_connect_code_expires') }}</p>
                @elseif ($qrCodeUrl)
                    <div class="flex flex-col sm:flex-row gap-5 items-start">
                        <img src="{{ $qrCodeUrl }}" alt="{{ __('messages.whatsapp_connect_qr_alt') }}"
                             class="w-48 h-48 sm:w-56 sm:h-56 max-w-full rounded-lg bg-white p-2 shrink-0">
                        <div class="space-y-4 text-sm min-w-0 flex-1">
                            <p class="text-gray-300">{{ __('messages.whatsapp_connect_scan_steps') }}</p>

                            <form wire:submit="pedirCodigo" class="space-y-2">
                                <label for="pairing-phone-link" class="ui-label">{{ __('messages.whatsapp_connect_use_code') }}</label>
                                <div class="flex flex-wrap sm:flex-nowrap gap-2">
                                    <input id="pairing-phone-link" wire:model="pairingPhone" type="tel" inputmode="tel" placeholder="(47) 99999-0000"
                                        class="ui-control flex-1 min-w-0" @error('pairingPhone') aria-invalid="true" aria-describedby="pairing-phone-link-error" @enderror>
                                    <button type="submit"
                                        class="ui-btn ui-btn-secondary">
                                        {{ __('messages.whatsapp_connect_submit_code') }}
                                    </button>
                                </div>
                                @error('pairingPhone') <p id="pairing-phone-link-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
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
                        <label for="channel-name" class="ui-label">{{ __('messages.channel_name') }}</label>
                        <input id="channel-name" wire:model="nome" type="text" maxlength="100" placeholder="{{ __('messages.whatsapp_connect_name_hint') }}"
                            class="ui-control" @error('nome') aria-invalid="true" aria-describedby="channel-name-error" @enderror>
                        @error('nome') <p id="channel-name-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="channel-role" class="ui-label">{{ __('autonomy.channel_role') }}</label>
                        <select id="channel-role" wire:model.live="funcao" class="ui-control" aria-describedby="channel-role-hint">
                            @foreach ($roles as $role)
                                <option value="{{ $role }}">{{ __('autonomy.channel_role_' . $role) }}</option>
                            @endforeach
                        </select>
                        <p id="channel-role-hint" class="text-xs text-gray-400 mt-1">{{ __($manual ? 'autonomy.manual_role_hint' : 'autonomy.channel_role_hint') }}</p>
                        @error('funcao') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    @unless ($manual)
                        <div>
                            <label for="channel-assistant" class="ui-label">{{ __('autonomy.assistant_name') }}</label>
                            <input id="channel-assistant" wire:model="assistenteNome" type="text" maxlength="40" placeholder="{{ __('autonomy.assistant_name_placeholder') }}"
                                class="ui-control" aria-describedby="channel-assistant-hint @error('assistenteNome') channel-assistant-error @enderror" @error('assistenteNome') aria-invalid="true" @enderror>
                            <p id="channel-assistant-hint" class="text-xs text-gray-400 mt-1">{{ __('autonomy.assistant_name_hint') }}</p>
                            @error('assistenteNome') <p id="channel-assistant-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @endunless
                    @if ($funcao === 'comercial')
                    <div>
                        <label for="channel-daily-limit" class="ui-label">{{ __('messages.daily_prospecting_limit') }}</label>
                        <input id="channel-daily-limit" wire:model="limiteDiario" type="number" min="1" max="1000"
                            class="ui-control" @error('limiteDiario') aria-invalid="true" aria-describedby="channel-daily-limit-error" @enderror>
                        <p class="text-xs text-gray-400 mt-1">{{ __('messages.daily_prospecting_limit_hint') }}</p>
                        @error('limiteDiario') <p id="channel-daily-limit-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    @endif
                </div>

                @unless ($manual)
                    <label class="flex items-center gap-2 text-sm text-gray-400 cursor-pointer">
                        <input wire:model="isDefault" type="checkbox" class="rounded border-gray-600 bg-gray-800 text-green-500">
                        {{ __('messages.channel_default') }}
                    </label>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="channel-agent" class="ui-label">{{ __('messages.whatsapp_channel_agent') }}</label>
                            <select id="channel-agent" wire:model="agentId" class="ui-control">
                                <option value="">{{ __('messages.whatsapp_channel_agent_default') }}</option>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}">{{ $agent->nome }} · {{ __($agent->tipo === 'prospeccao' ? 'messages.whatsapp_channel_agent_prospecting' : 'messages.whatsapp_channel_agent_support') }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-gray-400">{{ __('messages.whatsapp_channel_agent_hint') }}</p>
                            @error('agentId') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="channel-handoff-whatsapp" class="ui-label">{{ __('messages.whatsapp_channel_handoff_phone') }}</label>
                            <input id="channel-handoff-whatsapp" wire:model="handoffWhatsapp" type="tel" inputmode="tel" maxlength="32" placeholder="(47) 99999-0000"
                                class="ui-control" @error('handoffWhatsapp') aria-invalid="true" aria-describedby="channel-handoff-whatsapp-error" @enderror>
                            <p class="mt-1 text-xs text-gray-400">{{ __('messages.whatsapp_channel_handoff_phone_hint') }}</p>
                            @error('handoffWhatsapp') <p id="channel-handoff-whatsapp-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    </div>
                @endunless

                @unless ($editingId)
                    <div>
                        <label class="flex items-center gap-2 text-sm text-gray-400 cursor-pointer">
                            <input wire:model.live="usePairingCode" type="checkbox" class="rounded border-gray-600 bg-gray-800 text-green-500">
                            {{ __('messages.whatsapp_connect_use_code') }}
                        </label>
                        @if ($usePairingCode)
                            <div class="mt-3 max-w-xs">
                                <label for="pairing-phone" class="ui-label">{{ __('messages.whatsapp_connect_pairing_phone') }}</label>
                                <input id="pairing-phone" wire:model="pairingPhone" type="tel" inputmode="tel" placeholder="(47) 99999-0000"
                                    class="ui-control" @error('pairingPhone') aria-invalid="true" aria-describedby="pairing-phone-error" @enderror>
                                @error('pairingPhone') <p id="pairing-phone-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                @endunless

                <div class="flex gap-2">
                    <button type="submit" wire:loading.attr="disabled"
                        class="ui-btn ui-btn-primary">
                        {{ $editingId ? __('messages.whatsapp_save') : ($usePairingCode ? __('messages.whatsapp_connect_submit_code') : __('messages.whatsapp_connect_submit')) }}
                    </button>
                    <button type="button" wire:click="cancelar"
                        class="ui-btn ui-btn-secondary">
                        {{ __('messages.whatsapp_cancel') }}
                    </button>
                </div>
            </form>
        </div>
    @elseif ($showCloudForm)
        <div class="border border-blue-700/50 rounded-xl p-5 bg-gray-800/40">
            <h3 class="font-semibold text-white mb-1">{{ __('Conectar WhatsApp Cloud API (Oficial Meta)') }}</h3>
            <p class="text-xs text-gray-400 mb-4">
                Independente do WuzAPI — não migra números existentes. Configure o webhook em <code class="text-gray-300">/webhook/whatsapp-cloud</code>.
            </p>
            <form wire:submit="conectarCloud" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="cloud-name" class="ui-label">{{ __('Nome do canal') }}</label>
                        <input id="cloud-name" wire:model="nome" type="text" maxlength="100" placeholder="{{ __('Ex.: Atendimento Oficial') }}"
                            class="ui-control" @error('nome') aria-invalid="true" aria-describedby="cloud-name-error" @enderror>
                        @error('nome') <p id="cloud-name-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="cloud-numero" class="ui-label">{{ __('Número (E.164)') }}</label>
                        <input id="cloud-numero" wire:model="cloudNumero" type="tel" placeholder="+5511999990000"
                            class="ui-control" @error('cloudNumero') aria-invalid="true" aria-describedby="cloud-numero-error" @enderror>
                        @error('cloudNumero') <p id="cloud-numero-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="cloud-phone-id" class="ui-label">{{ __('Phone Number ID (Meta)') }}</label>
                        <input id="cloud-phone-id" wire:model="cloudPhoneNumberId" type="text" placeholder="Ex.: 104258972341098"
                            class="ui-control" @error('cloudPhoneNumberId') aria-invalid="true" aria-describedby="cloud-phone-id-error" @enderror>
                        @error('cloudPhoneNumberId') <p id="cloud-phone-id-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="cloud-role" class="ui-label">{{ __('autonomy.channel_role') }}</label>
                        <select id="cloud-role" wire:model.live="funcao" class="ui-control" aria-describedby="cloud-role-hint">
                            @foreach ($roles as $role)
                                <option value="{{ $role }}">{{ __('autonomy.channel_role_' . $role) }}</option>
                            @endforeach
                        </select>
                        <p id="cloud-role-hint" class="text-xs text-gray-400 mt-1">{{ __($manual ? 'autonomy.manual_role_hint' : 'autonomy.channel_role_hint') }}</p>
                        @error('funcao') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    @unless ($manual)
                        <div>
                            <label for="cloud-assistant" class="ui-label">{{ __('autonomy.assistant_name') }}</label>
                            <input id="cloud-assistant" wire:model="assistenteNome" type="text" maxlength="40" placeholder="{{ __('autonomy.assistant_name_placeholder') }}"
                                class="ui-control" aria-describedby="cloud-assistant-hint @error('assistenteNome') cloud-assistant-error @enderror" @error('assistenteNome') aria-invalid="true" @enderror>
                            <p id="cloud-assistant-hint" class="text-xs text-gray-400 mt-1">{{ __('autonomy.assistant_name_hint') }}</p>
                            @error('assistenteNome') <p id="cloud-assistant-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @endunless
                    @if ($funcao === 'comercial')
                    <div>
                        <label for="cloud-limit" class="ui-label">{{ __('messages.daily_prospecting_limit') }}</label>
                        <input id="cloud-limit" wire:model="limiteDiario" type="number" min="1" max="1000"
                            class="ui-control">
                    </div>
                    @endif
                    <div class="sm:col-span-2">
                        <label for="cloud-token" class="ui-label">{{ __('Access Token permanente (armazenado criptografado)') }}</label>
                        <input id="cloud-token" wire:model="cloudAccessToken" type="password" placeholder="EAA..."
                            class="ui-control" @error('cloudAccessToken') aria-invalid="true" aria-describedby="cloud-token-error" @enderror>
                        @error('cloudAccessToken') <p id="cloud-token-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    @unless ($manual)
                        <div>
                            <label for="cloud-agent" class="ui-label">{{ __('messages.whatsapp_channel_agent') }}</label>
                            <select id="cloud-agent" wire:model="agentId" class="ui-control">
                                <option value="">{{ __('messages.whatsapp_channel_agent_default') }}</option>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}">{{ $agent->nome }} · {{ __($agent->tipo === 'prospeccao' ? 'messages.whatsapp_channel_agent_prospecting' : 'messages.whatsapp_channel_agent_support') }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-gray-400">{{ __('messages.whatsapp_channel_agent_hint') }}</p>
                            @error('agentId') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="cloud-handoff-whatsapp" class="ui-label">{{ __('messages.whatsapp_channel_handoff_phone') }}</label>
                            <input id="cloud-handoff-whatsapp" wire:model="handoffWhatsapp" type="tel" inputmode="tel" maxlength="32" placeholder="+5511999990000"
                                class="ui-control" @error('handoffWhatsapp') aria-invalid="true" aria-describedby="cloud-handoff-whatsapp-error" @enderror>
                            <p class="mt-1 text-xs text-gray-400">{{ __('messages.whatsapp_channel_handoff_phone_hint') }}</p>
                            @error('handoffWhatsapp') <p id="cloud-handoff-whatsapp-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @endunless
                </div>
                @unless ($manual)
                    <label class="flex items-center gap-2 text-sm text-gray-400 cursor-pointer">
                        <input wire:model="isDefault" type="checkbox" class="rounded border-gray-600 bg-gray-800 text-green-500">
                        {{ __('messages.channel_default') }}
                    </label>
                @endunless
                <div class="flex gap-2">
                    <button type="submit" wire:loading.attr="disabled"
                        class="ui-btn ui-btn-primary">
                        {{ __('Salvar Canal Cloud API') }}
                    </button>
                    <button type="button" wire:click="cancelar"
                        class="ui-btn ui-btn-secondary">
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
                    class="ui-btn ui-btn-primary">
                    {{ __('messages.whatsapp_connect_button') }}
                </button>
                <button type="button" wire:click="abrirConexaoCloud"
                    class="ui-btn ui-btn-secondary">
                    {{ __('API Oficial (Cloud)') }}
                </button>
            </div>
        </div>
    @endif

    {{-- ── LISTA DE CANAIS ── --}}
    @if ($channels->isNotEmpty())
        <div class="border-t border-gray-800 pt-5 space-y-3">
            <h4 class="text-sm font-medium text-gray-300">{{ __('messages.whatsapp_channels_list') }}</h4>

            <div class="relative overflow-x-auto">
                <table class="ui-table ui-table-compact">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('messages.whatsapp_col_name') }}</th>
                            <th scope="col">{{ __('messages.whatsapp_col_number') }}</th>
                            <th scope="col">{{ __('messages.whatsapp_col_status') }}</th>
                            <th scope="col"><span class="sr-only">{{ __('messages.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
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
                                <td>
                                    <span class="font-medium text-white">{{ $channel->nome }}</span>
                                    <span class="block text-xs {{ $channel->isOfficial() ? 'text-blue-300' : 'text-gray-400' }}">{{ __('autonomy.channel_role_' . ($channel->funcao ?: 'comercial')) }}@if ($channel->assistente_nome) · {{ $channel->assistente_nome }}@endif</span>
                                    @if ($channel->agent)
                                        <span class="block text-xs text-gray-400">{{ $channel->agent->nome }}</span>
                                    @endif
                                    @if ($channel->handoff_whatsapp)
                                        <span class="block text-xs text-gray-400">{{ __('messages.whatsapp_channel_handoff_short', ['phone' => \App\Support\Phone::display($channel->handoff_whatsapp, $country)]) }}</span>
                                    @endif
                                    @if ($channel->id === $salesId)
                                        <span class="text-xs text-sky-300">{{ __('messages.whatsapp_main_contact') }}</span>
                                    @elseif ($channel->is_default && !$legacy)
                                        <span class="ml-2 inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-green-900/50 text-green-400 border border-green-800">{{ __('messages.whatsapp_default_badge') }}</span>
                                    @endif
                                </td>
                                <td class="text-xs text-gray-400">
                                    @if ($channel->numero)
                                        <span class="font-mono whitespace-nowrap">{{ \App\Support\Phone::display($channel->numero, $country) }}</span>
                                    @else
                                        <span class="italic">{{ __('messages.whatsapp_number_pending') }}</span>
                                    @endif
                                    @if ($channel->isCommercial())
                                        <span class="block text-gray-400">{{ __('messages.daily_limit_short', ['limit' => $channel->limite_diario_prospeccao]) }}</span>
                                    @endif
                                    @if ($channel->saude_verificada_em || $channel->limite_mensagens)
                                        <span class="block text-xs text-gray-400">{{ __('Limite do provedor') }} · {{ $channel->limite_mensagens ?: __('Não informado') }}</span>
                                        <span class="block text-xs text-gray-400">{{ __('Última verificação') }} · {{ $channel->saude_verificada_em?->format('d/m/Y H:i') ?? '—' }}</span>
                                    @endif
                                    @if ($channel->ativo && !$legacy)
                                        @php $webhookStale = !$channel->ultimo_webhook_em || $channel->ultimo_webhook_em->lt(now()->subHours((int) config('operations.webhook_stale_hours', 48))); @endphp
                                        <span class="block text-xs {{ $webhookStale ? 'text-amber-300' : 'text-gray-400' }}">{{ __('autonomy.last_webhook') }} · {{ $channel->ultimo_webhook_em?->format('d/m/Y H:i') ?? __('autonomy.last_webhook_never') }}</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($legacy)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded border text-xs bg-gray-800 text-gray-400 border-gray-700"
                                              title="{{ __('messages.whatsapp_legacy_hint') }}">{{ __('messages.whatsapp_legacy') }}</span>
                                        <span class="block mt-1 text-xs text-gray-500 max-w-xs">{{ __('messages.whatsapp_legacy_hint') }}</span>
                                    @elseif ($isCloud)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded border text-xs bg-blue-900/40 text-blue-300 border-blue-800">{{ __('Cloud API Oficial') }}</span>
                                    @else
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded border text-xs {{ $statusClass }}">{{ __('messages.whatsapp_status_' . $status) }}</span>
                                        @if ($reason && $status !== 'ready')
                                            <span class="block mt-1 text-xs text-gray-400 max-w-xs">{{ $reason }}</span>
                                        @endif
                                    @endif

                                    @if ($channel->isCommercial() && $channel->isProspectingPaused())
                                        <div class="mt-1.5 text-xs text-amber-300">
                                            {{ __('messages.channel_prospecting_paused', ['motivo' => __('messages.channel_pause_reason_' . $channel->pausa_motivo)]) }}
                                            <button wire:click="retomarProspeccao({{ $channel->id }})"
                                                wire:confirm="{{ __('messages.channel_resume_confirm') }}"
                                                class="block mt-0.5 underline hover:text-amber-200 rounded">
                                                {{ __('messages.channel_resume') }}
                                            </button>
                                        </div>
                                    @endif

                                    @unless ($legacy)
                                        <button wire:click="toggleAtivo({{ $channel->id }})"
                                            class="mt-1.5 inline-flex items-center px-2 py-0.5 rounded text-xs font-medium transition-colors
                                                {{ $channel->ativo ? 'bg-green-900/40 text-green-400 hover:bg-green-900/60' : 'bg-gray-700 text-gray-400 hover:bg-gray-600' }}">
                                            {{ $channel->ativo ? __('messages.whatsapp_active') : __('messages.whatsapp_inactive') }}
                                        </button>
                                    @endunless
                                </td>
                                <td>
                                    <div class="flex flex-wrap items-center gap-3 justify-end">
                                        @unless ($legacy)
                                            @if (!$channel->is_default && !$channel->isManual())
                                                <button wire:click="setDefault({{ $channel->id }})"
                                                    class="text-xs text-gray-400 hover:text-green-400 transition-colors focus-visible:underline">
                                                    {{ __('messages.whatsapp_set_default') }}
                                                </button>
                                            @endif
                                            <button wire:click="editar({{ $channel->id }})"
                                                class="text-xs text-gray-400 hover:text-blue-400 transition-colors focus-visible:underline">
                                                {{ __('messages.whatsapp_edit') }}
                                            </button>
                                            @if (!$isCloud)
                                                @if ($status === 'ready')
                                                    <button wire:click="desconectar({{ $channel->id }})"
                                                        wire:confirm="{{ __('messages.whatsapp_disconnect_confirm') }}"
                                                        class="text-xs text-gray-400 hover:text-amber-400 transition-colors focus-visible:underline">
                                                        {{ __('messages.whatsapp_disconnect') }}
                                                    </button>
                                                @else
                                                    <button wire:click="reconectar({{ $channel->id }})"
                                                        class="text-xs text-green-500 hover:text-green-400 transition-colors focus-visible:underline">
                                                        {{ __('messages.whatsapp_reconnect') }}
                                                    </button>
                                                @endif
                                            @endif
                                        @endunless
                                        <button wire:click="remover({{ $channel->id }})"
                                            wire:confirm="{{ __('messages.whatsapp_remove_confirm') }}"
                                            class="text-xs text-gray-400 hover:text-red-400 transition-colors focus-visible:underline">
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
