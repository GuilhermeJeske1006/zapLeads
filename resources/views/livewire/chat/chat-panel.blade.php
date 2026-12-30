<div class="flex h-[calc(100dvh-7rem)] sm:h-[calc(100dvh-8rem)] min-h-0 bg-gray-950 rounded-2xl border border-gray-800 overflow-hidden">

    {{-- Toast notification overlay --}}
    <div
        x-data="chatNotifications()"
        x-init="init()"
        @new-message-notification.window="handleNotification($event.detail)"
        class="fixed top-4 right-4 z-50 w-[340px] max-w-[calc(100%-2rem)] space-y-2 pointer-events-none"
    >
        <template x-for="toast in toasts" :key="toast.id">
            <div
                x-show="toast.visible"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-x-8"
                x-transition:enter-end="opacity-100 translate-x-0"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-x-0"
                x-transition:leave-end="opacity-0 translate-x-8"
                class="pointer-events-auto bg-gray-800 border border-gray-700 rounded-xl p-3 shadow-2xl flex items-start gap-3 cursor-pointer hover:bg-gray-750"
                @click="toast.visible = false"
            >
                <div class="w-9 h-9 rounded-full bg-linear-to-br from-green-500 to-emerald-700 flex items-center justify-center text-sm font-bold shrink-0 text-white"
                     x-text="toast.initials">
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-white truncate" x-text="toast.name"></p>
                    <p class="text-xs text-gray-400 truncate mt-0.5" x-text="toast.message"></p>
                </div>
                <div class="shrink-0 w-2 h-2 bg-green-500 rounded-full mt-1.5"></div>
            </div>
        </template>
    </div>

    {{-- Conversation List --}}
    <div class="{{ $activeConversation ? 'hidden lg:flex' : 'flex' }} w-full lg:w-72 xl:w-80 shrink-0 min-h-0 flex-col lg:border-r border-gray-800 bg-gray-900">
        {{-- Search & Channel Filter --}}
        <div class="p-4 border-b border-gray-800 space-y-2.5">
            <div class="relative">
                <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                </svg>
                <input wire:model.live.debounce.300ms="search"
                       type="text"
                       aria-label="{{ __('messages.search_conversations') }}"
                       placeholder="{{ __('messages.search_conversations') }}"
                       class="ui-control pl-9 pr-4"/>
            </div>
            @if ($filterChannels->count() > 1)
                <div class="flex gap-1.5 overflow-x-auto pb-0.5" role="group" aria-label="{{ __('messages.chat_filter_channel') }}">
                    <button type="button" wire:click="$set('channelFilterId', '')"
                            aria-pressed="{{ $channelFilterId === '' ? 'true' : 'false' }}"
                            class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-medium border transition-colors {{ $channelFilterId === '' ? 'bg-green-600/20 border-green-500/40 text-green-300' : 'border-gray-700 text-gray-400 hover:text-gray-200' }}">
                        {{ __('messages.chat_all_channels') }}
                        @if ($unreadByChannel->sum() > 0)
                            <span class="min-w-4 h-4 px-1 rounded-full bg-green-500 text-white text-[10px] font-bold inline-flex items-center justify-center">{{ $unreadByChannel->sum() > 99 ? '99+' : $unreadByChannel->sum() }}</span>
                        @endif
                    </button>
                    @foreach ($filterChannels as $filterChannel)
                        @php
                            $chipState = !$filterChannel->ativo ? 'inactive' : ($filterChannel->isUnlinked() ? 'unlinked' : 'linked');
                            $chipStateLabel = ['inactive' => __('Desativado'), 'unlinked' => __('Desconectado'), 'linked' => __('Conectado')][$chipState];
                            $chipUnread = $unreadByChannel->get($filterChannel->id, 0);
                            $chipActive = $channelFilterId === (string) $filterChannel->id;
                        @endphp
                        <button type="button" wire:key="chat-channel-{{ $filterChannel->id }}"
                                wire:click="$set('channelFilterId', '{{ $filterChannel->id }}')"
                                aria-pressed="{{ $chipActive ? 'true' : 'false' }}"
                                title="{{ $filterChannel->nome }}{{ $filterChannel->numero ? ' · ' . $filterChannel->numero : '' }} · {{ $chipStateLabel }}"
                                class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-medium border transition-colors {{ $chipActive ? 'bg-green-600/20 border-green-500/40 text-green-300' : 'border-gray-700 text-gray-400 hover:text-gray-200' }}">
                            <span class="w-2 h-2 rounded-full {{ ['inactive' => 'bg-gray-500', 'unlinked' => 'bg-red-500', 'linked' => 'bg-green-500'][$chipState] }}" aria-hidden="true"></span>
                            @if ($filterChannel->isManual())
                                <span>{{ __('autonomy.channel_role_' . $filterChannel->funcao) }} · {{ $filterChannel->numero ?: $filterChannel->nome }}</span>
                            @else
                                <span class="max-w-32 truncate">{{ $filterChannel->assistente_nome ?: $filterChannel->nome }}</span>
                            @endif
                            <span class="sr-only">({{ $chipStateLabel }})</span>
                            @if ($chipUnread > 0)
                                <span class="min-w-4 h-4 px-1 rounded-full bg-green-500 text-white text-[10px] font-bold inline-flex items-center justify-center">{{ $chipUnread > 99 ? '99+' : $chipUnread }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            @endif
            <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('operations.chat_filter_label') }}">
                <button type="button" wire:click="$set('modeFilter', 'all')"
                        aria-pressed="{{ $modeFilter === 'all' ? 'true' : 'false' }}"
                        class="px-2.5 py-1 rounded-full text-xs font-medium border transition-colors {{ $modeFilter === 'all' ? 'bg-green-600/20 border-green-500/40 text-green-300' : 'border-gray-700 text-gray-400 hover:text-gray-200' }}">
                    {{ __('operations.chat_filter_all') }}
                </button>
                <button type="button" wire:click="$set('modeFilter', 'unread')"
                        aria-pressed="{{ $modeFilter === 'unread' ? 'true' : 'false' }}"
                        class="px-2.5 py-1 rounded-full text-xs font-medium border transition-colors {{ $modeFilter === 'unread' ? 'bg-green-600/20 border-green-500/40 text-green-300' : 'border-gray-700 text-gray-400 hover:text-gray-200' }}">
                    {{ __('operations.chat_filter_unread') }}
                </button>
                <button type="button" wire:click="$set('modeFilter', 'awaiting_human')"
                        aria-pressed="{{ $modeFilter === 'awaiting_human' ? 'true' : 'false' }}"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium border transition-colors {{ $modeFilter === 'awaiting_human' ? 'bg-amber-500/20 border-amber-500/50 text-amber-200' : 'border-gray-700 text-gray-400 hover:text-gray-200' }}">
                    <span>{{ __('operations.chat_filter_awaiting_human') }}</span>
                    @if ($awaitingHumanCount > 0)
                        <span class="min-w-4 h-4 px-1 rounded-full bg-amber-500 text-gray-950 text-[10px] font-bold inline-flex items-center justify-center">{{ $awaitingHumanCount > 99 ? '99+' : $awaitingHumanCount }}</span>
                    @endif
                </button>
            </div>
        </div>

        {{-- List --}}
        <div class="flex-1 min-h-0 overflow-y-auto divide-y divide-gray-800/50">
            @forelse ($conversations as $conv)
                @php $lastAt = $conv->last_message_at?->copy()->setTimezone($timezone); @endphp
                <button wire:click="selectConversation({{ $conv->id }})"
                        class="w-full px-4 py-3 flex items-start gap-3 hover:bg-gray-800/50 transition-colors text-left
                               {{ $activeConversationId === $conv->id ? 'bg-gray-800' : '' }}">
                    <div class="relative shrink-0">
                        <div class="w-10 h-10 rounded-full bg-linear-to-br from-green-500 to-emerald-700 flex items-center justify-center text-sm font-bold text-white">
                            {{ mb_strtoupper(mb_substr($conv->display_name, 0, 1)) }}
                        </div>
                    </div>
                    <div class="flex-1 min-w-0">
                        <div class="flex justify-between items-start">
                            <span class="text-sm font-semibold {{ $conv->unread_count > 0 ? 'text-white' : 'text-gray-300' }} truncate">
                                {{ $conv->display_name }}
                            </span>
                            <span class="text-xs {{ $conv->unread_count > 0 ? 'text-green-400 font-medium' : 'text-gray-500' }} ml-2 shrink-0">
                                @if ($lastAt)
                                    @if ($lastAt->isToday())
                                        {{ $lastAt->format('H:i') }}
                                    @elseif ($lastAt->isYesterday())
                                        ontem
                                    @else
                                        {{ $lastAt->format('d/m') }}
                                    @endif
                                @endif
                            </span>
                        </div>
                        @if ($conv->whatsappChannel)
                            <p class="truncate text-xs text-gray-400">{{ $conv->whatsappChannel->nome }}</p>
                        @endif
                        <p class="text-xs {{ $conv->unread_count > 0 ? 'text-gray-200 font-medium' : 'text-gray-400' }} truncate mt-0.5">
                            {{ $conv->last_message }}
                        </p>
                        @if ($conv->whatsappChannel?->isManual())
                            <span class="mt-1 inline-flex rounded-full bg-sky-500/15 px-2 py-0.5 text-[10px] font-medium text-sky-300">
                                {{ __('autonomy.channel_role_' . $conv->whatsappChannel->funcao) }}
                            </span>
                        @elseif ($conv->automation_mode === 'awaiting_human')
                            <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-amber-500/15 border border-amber-500/40 px-2 py-0.5 text-[10px] font-semibold text-amber-300">
                                {{ __('operations.badge_awaiting_human') }}
                            </span>
                        @elseif ($conv->automation_mode === 'human')
                            <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-sky-500/15 border border-sky-500/40 px-2 py-0.5 text-[10px] font-medium text-sky-300">
                                {{ __('operations.badge_human') }}
                            </span>
                        @endif
                    </div>
                    @if ($conv->unread_count > 0)
                        <span class="shrink-0 min-w-5 h-5 bg-green-500 rounded-full text-xs text-white flex items-center justify-center font-bold px-1">
                            {{ $conv->unread_count > 99 ? '99+' : $conv->unread_count }}
                        </span>
                    @endif
                </button>
            @empty
                <div class="p-8 text-center text-gray-500 text-sm">
                    {{ __('messages.no_conversations') }}
                </div>
            @endforelse
        </div>
    </div>

    {{-- Chat Area --}}
    <div class="{{ $activeConversation ? 'flex' : 'hidden lg:flex' }} flex-1 flex-col min-w-0 min-h-0">
        @if ($activeConversation)
            @php
                $replyChannel = $activeConversation->whatsappChannel;
                $manual = $replyChannel?->isManual();
            @endphp
            @if ($manual)
                <div class="px-4 py-2 text-sm text-sky-300 bg-gray-900">
                    {{ __('autonomy.channel_role_' . $replyChannel->funcao) }} · {{ $replyChannel->numero }}
                </div>
            @elseif ($activeConversation->automation_mode !== 'bot')
                <div class="p-3 text-sm text-yellow-300 bg-gray-900 flex items-center justify-between gap-2">
                    <span>{{ __('operations.mode_' . $activeConversation->automation_mode) }}</span>
                    <button type="button" wire:click="returnToBot" class="px-3 py-2 border border-gray-700 rounded-lg">{{ __('operations.return_bot') }}</button>
                </div>
            @endif
            {{-- Chat Header --}}
            <div class="px-4 sm:px-6 py-4 bg-gray-900 border-b border-gray-800 flex items-center gap-3 sm:gap-4">
                <button type="button" wire:click="closeConversation" aria-label="{{ __('Voltar para conversas') }}"
                        class="lg:hidden shrink-0 w-11 h-11 -ml-1 flex items-center justify-center rounded-lg text-gray-300 hover:text-white hover:bg-gray-800">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </button>
                <div class="w-10 h-10 rounded-full bg-linear-to-br from-green-500 to-emerald-700 flex items-center justify-center text-sm font-bold text-white shrink-0">
                    {{ mb_strtoupper(mb_substr($activeConversation->display_name, 0, 1)) }}
                </div>
                <div class="flex-1 min-w-0">
                    <h3 class="text-sm font-semibold text-white truncate">{{ $activeConversation->display_name }}</h3>
                    <p class="text-xs text-gray-400 truncate">
                        {{ $activeConversation->telefone }}
                        @if($activeConversation->whatsappChannel)
                            <span class="mx-1 text-gray-500">·</span>
                            <span class="text-green-500">{{ $activeConversation->whatsappChannel->nome }}</span>
                        @endif
                    </p>
                </div>
                @if (!$manual && $activeConversation->automation_mode === 'bot' && $activeConversation->status !== 'blocked')
                    <button type="button" wire:click="takeOverConversation"
                            class="ui-btn ui-btn-sm ui-btn-secondary shrink-0"
                            title="{{ __('O bot para de responder este contato até você devolver a conversa.') }}">
                        {{ __('Assumir conversa') }}
                    </button>
                @endif
            </div>

            @if ($customFieldDefs->isNotEmpty())
                <details class="px-4 sm:px-6 py-2 bg-gray-900/70 border-b border-gray-800 text-xs">
                    <summary class="cursor-pointer select-none text-gray-300 font-medium">Campos personalizados da conversa ({{ $customFieldDefs->count() }})</summary>
                    <form wire:submit="saveCustomFields" class="mt-3 pb-2 grid grid-cols-1 sm:grid-cols-3 gap-2 items-end">
                        @foreach ($customFieldDefs as $cf)
                            <div wire:key="chat-cf-{{ $cf->id }}">
                                @if ($cf->field_type === 'boolean')
                                    <label class="inline-flex items-center gap-2 text-gray-200">
                                        <input type="checkbox" wire:model="customFieldValues.{{ $cf->key }}">
                                        {{ $cf->label }}
                                    </label>
                                @elseif ($cf->field_type === 'enum')
                                    <label for="chat-cf-{{ $cf->key }}" class="block text-gray-400 mb-1">{{ $cf->label }}</label>
                                    <select id="chat-cf-{{ $cf->key }}" wire:model="customFieldValues.{{ $cf->key }}" class="ui-control ui-control-sm">
                                        <option value="">{{ __('Selecione...') }}</option>
                                        @foreach ((array) $cf->options as $opt)
                                            <option value="{{ $opt }}">{{ $opt }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <label for="chat-cf-{{ $cf->key }}" class="block text-gray-400 mb-1">{{ $cf->label }}</label>
                                    <input id="chat-cf-{{ $cf->key }}"
                                           type="{{ $cf->field_type === 'date' ? 'date' : (in_array($cf->field_type, ['integer', 'number'], true) ? 'number' : 'text') }}"
                                           @if ($cf->field_type === 'number') step="any" @endif
                                           wire:model="customFieldValues.{{ $cf->key }}"
                                           class="w-full px-2.5 py-1.5 bg-gray-800 border border-gray-700 rounded-lg text-xs text-gray-200">
                                @endif
                            </div>
                        @endforeach
                        <div>
                            <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-primary">
                                {{ __('Salvar') }}
                            </button>
                        </div>
                    </form>
                    @error('customFieldValues') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                </details>
            @endif

            {{-- Messages --}}
            <div class="flex-1 min-h-0 overflow-y-auto p-4 space-y-1"
                 id="messages-container"
                 x-data="{ scrollToBottom() { this.$el.scrollTop = this.$el.scrollHeight; } }"
                 x-init="$nextTick(() => scrollToBottom())"
                 x-on:message-sent.window="$nextTick(() => scrollToBottom())"
                 x-on:new-message-notification.window="$nextTick(() => scrollToBottom())">

                @php $lastDate = null; $lastSender = null; @endphp

                @foreach ($messages as $msg)
                    @php
                        $sentAt = $msg->created_at->copy()->setTimezone($timezone);
                        $msgDate = $sentAt->format('Y-m-d');
                        $isNewDate = $msgDate !== $lastDate;
                        $isSameSender = $msg->sender === $lastSender && !$isNewDate;
                        $lastDate = $msgDate;
                        $lastSender = $msg->sender;
                    @endphp

                    {{-- Date separator --}}
                    @if ($isNewDate)
                        <div class="flex items-center gap-3 py-3">
                            <div class="flex-1 border-t border-gray-800"></div>
                            <span class="text-xs text-gray-500 bg-gray-950 px-2">
                                @if ($sentAt->isToday())
                                    Hoje
                                @elseif ($sentAt->isYesterday())
                                    Ontem
                                @else
                                    {{ $sentAt->translatedFormat('d \d\e F \d\e Y') }}
                                @endif
                            </span>
                            <div class="flex-1 border-t border-gray-800"></div>
                        </div>
                    @endif

                    <div class="flex {{ $msg->isFromUser() ? 'justify-end' : 'justify-start' }} {{ $isSameSender ? 'mt-0.5' : 'mt-2' }}">
                        <div class="min-w-0 max-w-[85%] lg:max-w-md xl:max-w-lg break-words">
                            <div class="px-4 py-2 rounded-2xl text-sm leading-relaxed
                                {{ $msg->isFromUser()
                                    ? 'bg-green-600 text-white ' . ($isSameSender ? 'rounded-br-md' : 'rounded-br-sm')
                                    : 'bg-gray-800 text-gray-100 ' . ($isSameSender ? 'rounded-bl-md' : 'rounded-bl-sm') }}">
                                @if ($msg->type === 'image' && $msg->media_url)
                                    <img src="{{ $msg->media_url }}" alt="" class="rounded-lg max-w-full sm:max-w-xs mb-1">
                                @endif
                                @if ($msg->type === 'audio' && $msg->transcribed_at)
                                    <span class="block text-xs opacity-60">🎤 {{ __('messages.audio_transcribed') }}</span>
                                @endif
                                <span class="whitespace-pre-wrap">{{ $msg->message }}</span>
                                @if ($msg->ai_generated)
                                    <span class="ml-1 text-xs opacity-60">✨</span>
                                @endif
                            </div>
                            <div class="flex {{ $msg->isFromUser() ? 'justify-end' : 'justify-start' }} mt-0.5 items-center gap-1 px-1">
                                @if ($msg->isFromUser())
                                    <span class="text-xs text-gray-500">{{ $msg->authorLabel() }} ·</span>
                                @endif
                                <span class="text-xs text-gray-500">{{ $sentAt->format('H:i') }}</span>
                                @if ($msg->isFromUser())
                                    @if ($msg->status === 'sending')
                                        <svg class="w-3.5 h-3.5 text-gray-500 animate-pulse" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 14H9V8h2v8zm4 0h-2V8h2v8z"/>
                                        </svg>
                                    @elseif ($msg->status === 'sent')
                                        <svg class="w-3.5 h-3.5 text-gray-500" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/>
                                        </svg>
                                    @elseif ($msg->status === 'delivered')
                                        <span class="text-xs text-gray-500 leading-none">✓✓</span>
                                    @elseif ($msg->status === 'read')
                                        <span class="text-xs text-blue-400 leading-none font-medium">✓✓</span>
                                    @elseif ($msg->status === 'unknown')
                                        <span class="text-xs text-yellow-400" title="{{ __('autonomy.message_unknown_hint') }}">{{ __('autonomy.message_unknown') }}</span>
                                    @elseif ($msg->status === 'failed')
                                        <svg class="w-3.5 h-3.5 text-red-400" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>
                                        </svg>
                                        <span class="text-xs text-red-400">
                                            {{ $msg->failureReason() }}
                                        </span>
                                    @endif
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- AI Suggestion --}}
            @if (!$manual && $aiSuggestion)
                <div class="px-6 py-3 bg-gray-900/50 border-t border-gray-800">
                    <div class="flex items-start gap-3 bg-gray-800 rounded-xl p-3">
                        <span class="text-lg shrink-0">✨</span>
                        <div class="flex-1 min-w-0">
                            <p class="text-xs text-green-400 font-medium mb-1">{{ __('messages.ai_suggestion') }}</p>
                            <p class="text-sm text-gray-200">{{ $aiSuggestion }}</p>
                        </div>
                        <button wire:click="useAISuggestion"
                                class="ui-btn ui-btn-sm ui-btn-primary shrink-0">
                            {{ __('messages.use') }}
                        </button>
                    </div>
                </div>
            @endif

            {{-- Input --}}
            <div class="px-6 py-4 bg-gray-900 border-t border-gray-800">
                @if (($manual || $activeConversation->channel_scope_id) && !$replyChannel?->canSend())
                    <p class="ui-alert-warning mb-2 text-xs" role="status">{{ __('messages.whatsapp_assigned_channel_unavailable') }}</p>
                @elseif (!$replyChannel || !$replyChannel->canSend())
                    <p class="ui-alert-warning mb-2 text-xs" role="status">{{ __('Este número está desativado: a mensagem não sai. Ative o número em Canais ou escolha outro número para enviar.') }}</p>
                @elseif ($replyChannel->isUnlinked())
                    <p class="ui-alert-warning mb-2 text-xs" role="status">{{ __('Este número está desconectado do celular: a mensagem só sai depois de conectar de novo em Canais.') }}</p>
                @endif
                @if(!$manual && !$activeConversation->channel_scope_id && ($channels->count() > 1 || ($channels->isNotEmpty() && !$replyChannel?->canSend())))
                    <div class="mb-2 flex items-center gap-2">
                        <label for="chat-send-from" class="text-xs text-gray-500">{{ __('Enviar de:') }}</label>
                        <select id="chat-send-from" wire:change="changeChannel($event.target.value)"
                                class="ui-control ui-control-sm w-auto">
                            @unless ($channels->contains('id', $selectedChannelId))
                                <option value="" disabled selected>{{ __('Escolha o número') }}</option>
                            @endunless
                            @foreach($channels as $channel)
                                <option value="{{ $channel->id }}" {{ $selectedChannelId === $channel->id ? 'selected' : '' }}>
                                    {{ $channel->nome }} · {{ $channel->numero }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if ($redirectChannels !== [])
                    <div class="mb-2 flex items-center gap-2">
                        <label for="chat-channel-redirect" class="text-xs text-gray-400">{{ __('messages.whatsapp_redirect_label') }}</label>
                        <select id="chat-channel-redirect" x-data class="ui-control ui-control-sm w-auto"
                                x-on:change="if ($event.target.value) $wire.prepareChannelRedirect($event.target.value); $event.target.selectedIndex = 0">
                            <option value="">{{ __('messages.whatsapp_redirect_choose') }}</option>
                            @foreach ($redirectChannels as $channelId => $destination)
                                <option value="{{ $channelId }}">{{ $destination['nome'] }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="flex items-end gap-3">
                    @unless ($manual)
                        <button wire:click="suggestWithAI"
                                wire:loading.attr="disabled"
                                class="shrink-0 w-11 h-11 bg-gray-800 hover:bg-gray-700 rounded-xl flex items-center justify-center transition-colors"
                                title="{{ __('messages.ai_suggest_reply') }}">
                            <span wire:loading.remove wire:target="suggestWithAI" class="text-lg">✨</span>
                            <svg wire:loading wire:target="suggestWithAI" class="w-4 h-4 text-green-400 animate-spin" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                            </svg>
                        </button>
                    @endunless

                    <div class="flex-1 min-w-0 relative">
                        <textarea aria-label="{{ __('Mensagem') }}" wire:model="newMessage"
                                  @keydown.enter="if (!$event.shiftKey && !$event.isComposing) { $event.preventDefault(); $wire.sendMessage(); }"
                                  rows="1"
                                  placeholder="{{ __('messages.type_message') }}"
                                  class="ui-control resize-none" @error('newMessage') aria-invalid="true" aria-describedby="chat-message-error" @enderror></textarea>
                        @error('newMessage') <p id="chat-message-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        <span wire:loading wire:target="sendMessage" role="status" class="text-xs">{{ __('messages.sending') }}</span>
                    </div>

                    <button aria-label="{{ __('Enviar mensagem') }}" wire:click="sendMessage"
                            wire:loading.attr="disabled"
                            class="shrink-0 w-11 h-11 bg-green-600 hover:bg-green-500 rounded-xl flex items-center justify-center transition-colors">
                        <svg wire:loading.remove wire:target="sendMessage" class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/>
                        </svg>
                        <svg wire:loading wire:target="sendMessage" class="w-4 h-4 text-white animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                        </svg>
                    </button>
                </div>
            </div>
        @else
            <div class="flex-1 flex items-center justify-center">
                <div class="text-center">
                    <div class="w-20 h-20 mx-auto mb-4 bg-gray-800 rounded-full flex items-center justify-center">
                        <svg class="w-10 h-10 text-gray-500" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>
                        </svg>
                    </div>
                    <p class="text-gray-500 text-sm">{{ __('messages.select_conversation') }}</p>
                </div>
            </div>
        @endif
    </div>
</div>

<script>
function chatNotifications() {
    return {
        toasts: [],
        originalTitle: document.title,
        unreadCount: 0,

        init() {
            if ('Notification' in window && Notification.permission === 'default') {
                Notification.requestPermission();
            }
        },

        handleNotification(data) {
            const conv = data.conversation;
            const activeId = data.activeConversationId;

            // Don't notify for the currently open conversation
            if (conv.id === activeId) return;

            this.addToast(conv);
            this.playSound();
            this.updateTabTitle();

            if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
                const notif = new Notification(conv.display_name, {
                    body: conv.last_message,
                    icon: '/favicon/favicon-96x96.png',
                    tag: 'chat-' + conv.id,
                });
                notif.onclick = () => { window.focus(); notif.close(); };
            }
        },

        addToast(conv) {
            const id = Date.now();
            const name = conv.display_name || conv.telefone || 'Contato';
            this.toasts.push({
                id,
                visible: true,
                name,
                message: conv.last_message || '',
                initials: name.charAt(0).toUpperCase(),
            });
            setTimeout(() => {
                const idx = this.toasts.findIndex(t => t.id === id);
                if (idx >= 0) this.toasts[idx].visible = false;
                setTimeout(() => {
                    this.toasts = this.toasts.filter(t => t.id !== id);
                }, 300);
            }, 5000);
        },

        updateTabTitle() {
            this.unreadCount++;
            document.title = '(' + this.unreadCount + ') ' + this.originalTitle;

            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) {
                    this.unreadCount = 0;
                    document.title = this.originalTitle;
                }
            }, { once: true });
        },

        playSound() {
            try {
                const ctx = new (window.AudioContext || window.webkitAudioContext)();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.type = 'sine';
                osc.frequency.setValueAtTime(880, ctx.currentTime);
                osc.frequency.setValueAtTime(1100, ctx.currentTime + 0.08);
                gain.gain.setValueAtTime(0, ctx.currentTime);
                gain.gain.linearRampToValueAtTime(0.15, ctx.currentTime + 0.01);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.25);
                osc.start(ctx.currentTime);
                osc.stop(ctx.currentTime + 0.25);
            } catch (e) {}
        },
    }
}
</script>
