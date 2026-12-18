@php
    $card = 'ui-card';
    $input = 'ui-control';
    $label = 'ui-label';
    $primary = 'ui-btn ui-btn-primary';
    $ghost = 'ui-btn ui-btn-sm ui-btn-secondary';
    $toggles = [
        ['action' => 'alternarEnvioAutomatico', 'on' => $empresa->prospeccao_envio_automatico, 'title' => 'autopilot_auto_send', 'hint' => 'autopilot_auto_send_hint', 'confirm' => 'autopilot_auto_send_confirm'],
        ['action' => 'alternarIndicacaoAutomatica', 'on' => (bool) $empresa->indicacao_envio_automatico, 'title' => 'autopilot_referral_auto', 'hint' => 'autopilot_referral_auto_hint', 'confirm' => 'autopilot_referral_auto_confirm'],
        ['action' => 'alternarLegitimoInteresse', 'on' => $empresa->legitimo_interesse_em !== null, 'title' => 'autopilot_legit_interest', 'hint' => 'autopilot_legit_interest_hint', 'confirm' => 'autopilot_legit_interest_confirm'],
        ['action' => 'alternarBot', 'on' => (bool) $empresa->bot_ativo, 'title' => 'autopilot_bot', 'hint' => 'autopilot_bot_hint', 'confirm' => null],
    ];
@endphp

<div class="max-w-5xl mx-auto space-y-5" wire:poll.30s.visible>
    @if($implementation->isNotEmpty())
        <section class="ui-card space-y-2">
            <h2 class="font-semibold">{{ __('conversation.watch') }}</h2>
            @foreach($implementation as $item)
                <p class="text-sm break-words"><strong>{{ $item['name'] }}</strong>
                    · {{ implode(' · ', array_map(fn ($issue) => __('conversation.watch_'.$issue), $item['issues'])) }}
                </p>
            @endforeach
        </section>
    @endif
    {{-- On / off --}}
    <section class="{{ $card }}" aria-labelledby="piloto-titulo">
        <div class="flex flex-wrap items-start gap-4">
            <div class="flex-1 min-w-0 basis-64">
                <h2 id="piloto-titulo" class="text-base font-semibold text-white">
                    {{ $empresa->piloto_ativo ? __('messages.autopilot_on') : __('messages.autopilot_off') }}
                </h2>
                <p class="text-sm text-gray-400 mt-1">{{ __('messages.autopilot_intro') }}</p>
                @if ($empresa->piloto_ultima_execucao_at)
                    <p class="text-xs text-gray-500 mt-2">{{ __('messages.autopilot_last_run', ['quando' => $empresa->piloto_ultima_execucao_at->diffForHumans()]) }}</p>
                @endif
            </div>
            <button type="button" wire:click="alternarPiloto" wire:loading.attr="disabled" aria-pressed="{{ $empresa->piloto_ativo ? 'true' : 'false' }}"
                    class="{{ $empresa->piloto_ativo ? 'px-5 py-2.5 bg-gray-800 hover:bg-gray-700 border border-gray-700 text-gray-200 text-sm font-medium rounded-xl' : $primary }}">
                {{ $empresa->piloto_ativo ? __('Pausar prospecção automática') : __('Iniciar prospecção automática') }}
            </button>
        </div>

        <a href="{{ route('prospeccao.index') }}" class="{{ $ghost }} inline-flex mt-4">
            {{ __('messages.prospecting_manual_search') }}
        </a>

        @if ($blockers)
            <div class="mt-4 rounded-xl border border-yellow-500/30 bg-yellow-500/10 p-3" role="status">
                <p class="text-sm font-medium text-yellow-300">{{ __('messages.autopilot_blockers') }}</p>
                <ul class="mt-1 list-disc list-inside text-sm text-yellow-200/90">
                    @foreach ($blockers as $blocker)
                        <li>{{ $blocker === 'infraestrutura' ? __('prospecting.infrastructure') : __("messages.autopilot_blocker_{$blocker}") }}</li>
                    @endforeach
                </ul>
            </div>
        @elseif ($stale)
            <p class="mt-4 text-sm text-yellow-300" role="status">{{ __('messages.autopilot_stale') }}</p>
        @endif

        <div class="mt-4 space-y-3 border-t border-gray-800 pt-4">
            @foreach ($toggles as $toggle)
                <label class="flex items-start gap-3 cursor-pointer" wire:key="{{ $toggle['action'] }}-{{ $toggle['on'] ? 1 : 0 }}">
                    <input type="checkbox" wire:click="{{ $toggle['action'] }}" @checked($toggle['on'])
                           @if ($toggle['confirm'] && !$toggle['on']) wire:confirm="{{ __('messages.' . $toggle['confirm']) }}" @endif
                           class="mt-0.5 rounded bg-gray-800 border-gray-600 text-green-600">
                    <span>
                        <span class="block text-sm text-gray-200">{{ __('messages.' . $toggle['title']) }}</span>
                        <span class="block text-xs text-gray-500">{{ __('messages.' . $toggle['hint']) }}</span>
                    </span>
                </label>
            @endforeach
            @if ($empresa->legitimo_interesse_em)
                <p class="text-xs text-gray-500">{{ __('messages.autopilot_legit_interest_record', ['quem' => \App\Models\User::find($empresa->legitimo_interesse_por)?->name ?? '—', 'quando' => $empresa->legitimo_interesse_em->timezone($empresa->timezone ?: config('app.timezone'))->format('d/m/Y H:i'), 'versao' => $empresa->legitimo_interesse_versao]) }}</p>
            @endif
        </div>
    </section>

    <form wire:submit="saveBotHours" class="{{ $card }} space-y-3">
        <h2 class="font-semibold text-white">{{ __('Horário do bot') }}</h2>
        <p class="text-sm text-gray-300">{{ __('Deixe os dois horários vazios para atender o dia todo. A agenda de reuniões é independente.') }} · {{ $empresa->timezone ?: config('app.timezone') }}</p>
        <div class="grid grid-cols-2 gap-3">
            @foreach (['botStart' => __('Início'), 'botEnd' => __('Fim')] as $key => $caption)
                <div>
                    <label class="{{ $label }}" for="{{ $key }}">{{ $caption }}</label>
                    <input type="time" class="{{ $input }}" wire:model="{{ $key }}" id="{{ $key }}">
                    @error($key) <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        <button class="ui-btn ui-btn-secondary" wire:loading.attr="disabled">{{ __('Salvar horário') }}</button>
    </form>

    <form wire:submit="salvarEsperaResposta" class="{{ $card }} space-y-3" aria-labelledby="espera-resposta-titulo">
        <h2 id="espera-resposta-titulo" class="text-base font-semibold text-white">{{ __('silence.reply_delay_title') }}</h2>
        <p class="text-xs text-gray-500">{{ __('silence.reply_delay_hint') }}</p>
        <div class="grid sm:grid-cols-2 gap-3">
            @foreach ([['botEsperaMin', 'reply_delay_min', 600], ['botEsperaMax', 'reply_delay_max', 600]] as [$model, $text, $max])
                <div>
                    <label for="piloto-{{ $model }}" class="{{ $label }}">{{ __("silence.{$text}") }}</label>
                    <input id="piloto-{{ $model }}" type="number" min="0" max="{{ $max }}" wire:model="{{ $model }}" class="{{ $input }}" @error($model) aria-invalid="true" aria-describedby="piloto-{{ $model }}-error" @enderror>
                    @error($model) <p id="piloto-{{ $model }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        <button type="submit" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('messages.save') }}</button>
    </form>

    <form wire:submit="salvarSilencio" class="{{ $card }} space-y-3" aria-labelledby="silencio-titulo">
        <h2 id="silencio-titulo" class="text-base font-semibold text-white">{{ __('silence.title') }}</h2>
        <p class="text-xs text-gray-500">{{ __('silence.hint') }}</p>
        <div class="grid sm:grid-cols-2 gap-3">
            @foreach ([['silencioCutucar', 'nudge_after', 720], ['silencioAvisar', 'alert_after', 1440]] as [$model, $text, $max])
                <div>
                    <label for="piloto-{{ $model }}" class="{{ $label }}">{{ __("silence.{$text}") }}</label>
                    <input id="piloto-{{ $model }}" type="number" min="0" max="{{ $max }}" wire:model="{{ $model }}" class="{{ $input }}" @error($model) aria-invalid="true" aria-describedby="piloto-{{ $model }}-error" @enderror>
                    @error($model) <p id="piloto-{{ $model }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        <button type="submit" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('messages.save') }}</button>
    </form>

    <section class="{{ $card }} space-y-3" aria-labelledby="commercial-outcomes">
        <h2 id="commercial-outcomes" class="text-base font-semibold text-white">{{ __('prospecting.outcomes_30_days') }}</h2>
        <dl class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3 text-sm">
            @foreach ($outcomes as $metric => $value)
                <div class="rounded-lg bg-gray-800/60 p-3">
                    <dt class="text-gray-400">{{ __('operations.metric_'.$metric) }}</dt>
                    <dd class="text-lg font-semibold text-white">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="text-xs text-gray-400">{{ __('prospecting.cost_estimate') }}</p>
    </section>

    <section class="{{ $card }} space-y-3" aria-labelledby="operation-readiness">
        <h2 id="operation-readiness" class="text-base font-semibold text-white">{{ __('prospecting.readiness') }}</h2>
        <dl class="grid sm:grid-cols-2 gap-2 text-sm">
            @foreach ($readiness['checks'] as $name => $check)
                <div class="flex justify-between gap-3 rounded-lg bg-gray-800/60 p-3">
                    <dt class="text-gray-300">{{ __('prospecting.check_'.$name) }}</dt>
                    <dd class="{{ $check['healthy'] ? 'text-emerald-300' : 'text-yellow-300' }}">{{ __('prospecting.'.($check['healthy'] ? 'healthy' : 'unhealthy')) }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="text-xs text-gray-400">{{ __('prospecting.internal_calendar') }}</p>
    </section>

    <section class="{{ $card }} space-y-3" aria-labelledby="opportunity-tasks">
        <h2 id="opportunity-tasks" class="text-base font-semibold text-white">{{ __('prospecting.tasks') }} <span class="text-sm text-yellow-300">{{ $overdueTasks }} {{ __('prospecting.overdue') }}</span></h2>
        @forelse ($tasks as $task)
            <article class="rounded-lg border border-gray-700 p-3 space-y-2" wire:key="opportunity-task-{{ $task->id }}">
                <p class="text-sm font-medium text-white">{{ $task->lead?->nome }} · {{ __('prospecting.action_'.$task->kind) }}</p>
                <p class="text-xs text-gray-400">{{ $when($task->due_at) }} · {{ __('prospecting.owner') }}: {{ $empresa->user?->name ?? __('prospecting.human') }}</p>
                <details>
                    <summary class="text-sm text-emerald-300 cursor-pointer">{{ __('prospecting.complete') }}</summary>
                <form wire:submit="concluirPendencia({{ $task->id }})" class="space-y-2">
                    <label for="task-resolution-{{ $task->id }}" class="{{ $label }}">{{ __('prospecting.resolution') }}</label>
                    <textarea id="task-resolution-{{ $task->id }}" wire:model="taskResolutions.{{ $task->id }}" maxlength="2000" required class="{{ $input }}" @error('taskResolutions.'.$task->id) aria-invalid="true" aria-describedby="task-resolution-{{ $task->id }}-error" @enderror></textarea>
                    @error('taskResolutions.'.$task->id) <p id="task-resolution-{{ $task->id }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    <label for="task-next-{{ $task->id }}" class="{{ $label }}">{{ __('prospecting.next_date') }}</label>
                    <input id="task-next-{{ $task->id }}" type="datetime-local" wire:model="taskNextDates.{{ $task->id }}" required class="{{ $input }}" @error('taskNextDates.'.$task->id) aria-invalid="true" aria-describedby="task-next-{{ $task->id }}-error" @enderror>
                    @error('taskNextDates.'.$task->id) <p id="task-next-{{ $task->id }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    <button type="submit" class="{{ $ghost }}" wire:loading.attr="disabled">{{ __('prospecting.complete') }}</button>
                </form>
                </details>
            </article>
        @empty
            <p class="text-sm text-gray-400">{{ __('prospecting.tasks_empty') }}</p>
        @endforelse
        <div class="overflow-x-auto max-w-full">
            {{ $tasks->links() }}
        </div>
    </section>

    <section class="{{ $card }} space-y-3">
        <h2 class="text-base font-semibold text-white">{{ __('operations.title') }}</h2>
        <p class="text-sm text-gray-400">{{ $empresa->operacao_pausada_at ? __('operations.paused') : __('operations.policy') }}</p>
        <details>
            <summary class="cursor-pointer text-sm font-medium py-3">{{ __('Ativação e pausa de toda a operação') }}</summary>
            <p class="text-sm text-gray-400 mb-3">{{ __('Ativar operação liga prospecção, atendimento e agenda. O modo autônomo também habilita envios automáticos e supervisão.') }}</p>
            <div class="flex flex-wrap gap-3">
            <button type="button" wire:click="ativarModoAutonomoTotal" wire:confirm="{{ __('operations.activate_full_auto_confirm') }}" class="{{ $primary }}">{{ __('operations.activate_full_auto') }}</button>
            <button type="button" wire:click="ativarOperacao" wire:confirm="{{ __($empresa->prospeccao_envio_automatico ? 'operations.activate_confirm_auto' : 'operations.activate_confirm') }}" class="{{ $ghost }}">{{ __('operations.activate') }}</button>
            <button type="button" wire:click="pausarOperacao" class="{{ $ghost }}">{{ __('operations.pause') }}</button>
            </div>
        </details>
        @error('operation') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
        <form wire:submit="salvarSupervisao" class="space-y-3">
            <div class="grid sm:grid-cols-2 gap-3">
                <div>
                    <label class="{{ $label }}" for="service-budget">{{ __('operations.service_budget') }}</label>
                    <input id="service-budget" type="number" step="0.1" min="0.1" max="100" wire:model="atendimentoDia" class="{{ $input }}" @error('atendimentoDia') aria-invalid="true" aria-describedby="service-budget-error" @enderror>
                    @error('atendimentoDia') <p id="service-budget-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="digest-frequency">{{ __('operations.digest_frequency') }}</label>
                    <select id="digest-frequency" wire:model="resumoFrequencia" class="{{ $input }}">
                        <option value="daily">{{ __('operations.daily') }}</option>
                        <option value="weekly">{{ __('operations.weekly') }}</option>
                    </select>
                </div>
                <div>
                    <label class="{{ $label }}" for="bot-return-hours">{{ __('operations.bot_return_hours') }}</label>
                    <input id="bot-return-hours" type="number" min="0" max="720" wire:model="retornoBotHoras" class="{{ $input }}" @error('retornoBotHoras') aria-invalid="true" aria-describedby="bot-return-hours-error" @enderror>
                    <p class="text-xs text-gray-500 mt-1">{{ __('operations.bot_return_hours_hint') }}</p>
                    @error('retornoBotHoras') <p id="bot-return-hours-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $label }}" for="meeting-auto-close-hours">{{ __('operations.meeting_auto_close_hours') }}</label>
                    <input id="meeting-auto-close-hours" type="number" min="0" max="168" wire:model="autoEncerrarReuniaoHoras" class="{{ $input }}" @error('autoEncerrarReuniaoHoras') aria-invalid="true" aria-describedby="meeting-auto-close-hours-error" @enderror>
                    <p class="text-xs text-gray-500 mt-1">{{ __('operations.meeting_auto_close_hours_hint') }}</p>
                    @error('autoEncerrarReuniaoHoras') <p id="meeting-auto-close-hours-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
            </div>
            <label class="flex items-start gap-3 cursor-pointer" for="notify-owner-whatsapp">
                <input id="notify-owner-whatsapp" type="checkbox" wire:model="notificarDonoWhatsapp" class="mt-0.5 rounded bg-gray-800 border-gray-600 text-green-600">
                <span>
                    <span class="block text-sm text-gray-200">{{ __('operations.notify_owner_whatsapp') }}</span>
                    <span class="block text-xs text-gray-500">{{ __('operations.notify_owner_whatsapp_hint') }}</span>
                </span>
            </label>
            <div>
                <label class="{{ $label }}" for="notify-owner-phone">{{ __('operations.notify_owner_phone') }}</label>
                <input id="notify-owner-phone" type="text" maxlength="32" wire:model="notificarDonoTelefone" placeholder="{{ __('operations.notify_owner_phone_placeholder') }}" class="{{ $input }}" @error('notificarDonoTelefone') aria-invalid="true" aria-describedby="notify-owner-phone-error" @enderror>
                @error('notificarDonoTelefone') <p id="notify-owner-phone-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>
            <label class="flex items-start gap-2 text-sm text-gray-200 cursor-pointer">
                <input type="checkbox" wire:model="botFluxoCompletoIa" class="mt-0.5 rounded bg-gray-800 border-gray-600 text-green-600">
                <span>
                    <span class="block">{{ __('operations.full_ai_flow') }}</span>
                    <span class="block text-xs text-gray-500">{{ __('operations.full_ai_flow_hint') }}</span>
                </span>
            </label>
            <button class="{{ $ghost }}">{{ __('messages.save') }}</button>
        </form>
        @foreach ($incidents as $incident)
            @php
                $incidentKind = explode(':', $incident->key, 2)[0];
                $incidentConvId = (int) ($incident->details['conversation_id'] ?? 0);
            @endphp
            <p class="text-sm text-yellow-300 flex flex-wrap items-center gap-2">
                <span>{{ __('operations.incident_' . $incidentKind) }} <span class="text-gray-500">#{{ $incident->id }}</span></span>
                @if ($incidentKind === 'human' && $incidentConvId > 0)
                    <a href="{{ route('chat.index', ['conversation' => $incidentConvId]) }}" class="text-xs font-medium text-emerald-300 underline hover:text-emerald-200">
                        {{ __('operations.open_conversation') }} →
                    </a>
                @endif
            </p>
        @endforeach
        <details class="text-sm text-gray-400">
            <summary>{{ __('operations.history') }}</summary>
            @foreach ($runs as $run)
                <p>{{ $run->started_at->timezone($empresa->timezone ?: 'America/Sao_Paulo')->format('d/m H:i') }} · {{ __('operations.run_' . $run->status) }}</p>
            @endforeach
        </details>
    </section>

    {{-- Today --}}
    <section class="grid grid-cols-2 lg:grid-cols-4 gap-3" aria-label="{{ __('messages.autopilot_today') }}">
        @foreach ($stats as $key => $value)
            <div class="ui-card">
                <p class="text-xs text-gray-500">{{ __("messages.{$key}") }}</p>
                <p class="text-xl font-semibold text-white mt-1 tabular-nums">{{ $value }}</p>
            </div>
        @endforeach
    </section>

    <section class="{{ $card }}" aria-labelledby="funil-titulo">
        <h2 id="funil-titulo" class="text-base font-semibold text-white">{{ __('messages.autopilot_funnel') }}</h2>
        <dl class="mt-2 divide-y divide-gray-800 text-sm">
            @foreach ($funnel as $step => $total)
                <div class="flex justify-between gap-3 py-2">
                    <dt class="text-gray-300">{{ __("messages.autopilot_funnel_{$step}") }}</dt>
                    <dd class="text-white tabular-nums">{{ $total }}</dd>
                </div>
            @endforeach
        </dl>
        @if ($ambiguous = $funnel['never_approached'] - $funnel['identified'])
            <a href="{{ route('leads.index', ['cnpj' => 'ambiguo']) }}" class="mt-2 inline-block text-sm text-emerald-300 underline">
                {{ trans_choice('messages.autopilot_funnel_ambiguous', $ambiguous, ['count' => $ambiguous]) }}
            </a>
        @endif
    </section>

    {{-- Meetings --}}
    <section class="{{ $card }}" aria-labelledby="reunioes-titulo">
        <h2 id="reunioes-titulo" class="text-base font-semibold text-white">{{ __('messages.meetings_title') }}</h2>
        @forelse ($meetings as $meeting)
            <div class="flex flex-wrap items-center gap-3 py-3 border-b border-gray-800 last:border-0" wire:key="meeting-{{ $meeting->id }}">
                <div class="flex-1 min-w-0 basis-48">
                    <button type="button" wire:click="$dispatch('open-lead-dossier', { id: {{ $meeting->lead_id }} })"
                            class="text-sm font-medium text-white hover:underline text-left rounded">
                        {{ $meeting->lead?->nome }}
                    </button>
                    <p class="text-xs text-gray-400">{{ $when($meeting->starts_at) }}@if ($meeting->seller) · {{ $meeting->seller->nome }}@endif</p>
                </div>
                @if ($meeting->ends_at->isPast())
                    <button type="button" wire:click="encerrarReuniao({{ $meeting->id }}, 'done')" class="{{ $ghost }}">{{ __('messages.meeting_done') }}</button>
                    <button type="button" wire:click="encerrarReuniao({{ $meeting->id }}, 'no_show')" class="{{ $ghost }}">{{ __('messages.meeting_no_show') }}</button>
                @else
                    <button type="button" wire:click="cancelarReuniao({{ $meeting->id }})" wire:confirm="{{ __('messages.meeting_cancel_confirm') }}" class="{{ $ghost }}">{{ __('messages.meeting_cancel') }}</button>
                @endif
            </div>
        @empty
            <p class="text-sm text-gray-500 mt-2">{{ __('messages.meetings_empty') }}</p>
        @endforelse
    </section>

    <div class="grid lg:grid-cols-2 gap-5">
        {{-- Limits --}}
        <form wire:submit="salvarLimites" class="{{ $card }} space-y-4">
            <h2 class="text-base font-semibold text-white">{{ __('messages.autopilot_limits') }}</h2>
            @foreach ([['abordagensDia', 'autopilot_per_day', '1'], ['buscasDia', 'autopilot_searches_per_day', '1'], ['gastoDia', 'autopilot_budget', '0.1']] as [$model, $text, $step])
                <div>
                    <label for="piloto-{{ $model }}" class="{{ $label }}">{{ __("messages.{$text}") }}</label>
                    <input id="piloto-{{ $model }}" type="number" step="{{ $step }}" min="0" wire:model="{{ $model }}" class="{{ $input }}" @error($model) aria-invalid="true" aria-describedby="piloto-{{ $model }}-error" @enderror>
                    @error($model) <p id="piloto-{{ $model }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
            @endforeach
            <button type="submit" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('messages.save') }}</button>
        </form>

        {{-- Agenda --}}
        <form wire:submit="salvarAgenda" class="{{ $card }} space-y-4">
            <h2 class="text-base font-semibold text-white">{{ __('messages.agenda_title') }}</h2>
            <label class="flex items-start gap-3 cursor-pointer">
                <input type="checkbox" wire:model="agendaAtiva" class="mt-0.5 rounded bg-gray-800 border-gray-600 text-green-600">
                <span class="text-sm text-gray-200">{{ __('messages.agenda_enable') }}</span>
            </label>
            <fieldset>
                <legend class="{{ $label }}">{{ __('messages.agenda_days') }}</legend>
                <div class="flex flex-wrap gap-x-4 gap-y-2">
                    @foreach (range(1, 7) as $day)
                        <label class="flex items-center gap-1.5 text-sm text-gray-300" for="piloto-agenda-dia-{{ $day }}">
                            <input id="piloto-agenda-dia-{{ $day }}" type="checkbox" value="{{ $day }}" wire:model="agendaDias" class="rounded bg-gray-800 border-gray-600 text-green-600">
                            {{ __("messages.weekday_{$day}") }}
                        </label>
                    @endforeach
                </div>
                @error('agendaDias') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
            </fieldset>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                @foreach ([['agendaInicio', 'agenda_from', 'time'], ['agendaFim', 'agenda_to', 'time'], ['agendaDuracao', 'agenda_length', 'number'], ['agendaAntecedencia', 'agenda_notice', 'number'], ['agendaHorizonte', 'agenda_horizon', 'number']] as [$model, $text, $type])
                    <div>
                        <label for="piloto-{{ $model }}" class="{{ $label }}">{{ __("messages.{$text}") }}</label>
                        <input id="piloto-{{ $model }}" type="{{ $type }}" wire:model="{{ $model }}" class="{{ $input }}" @error($model) aria-invalid="true" aria-describedby="piloto-{{ $model }}-error" @enderror>
                        @error($model) <p id="piloto-{{ $model }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                @endforeach
            </div>
            <button type="submit" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('messages.save') }}</button>

            <a href="{{ route('agenda.index') }}#agenda-connections" class="inline-flex min-h-11 items-center text-sm text-green-400 underline">{{ __('calendar.connections') }}</a>
        </form>
    </div>

    {{-- Log --}}
    <section class="{{ $card }}" aria-labelledby="atividade-titulo">
        <h2 id="atividade-titulo" class="text-base font-semibold text-white">{{ __('messages.autopilot_activity') }}</h2>
        <ul class="mt-2 divide-y divide-gray-800">
            @forelse ($events as $event)
                <li class="py-2 flex flex-wrap justify-between gap-2 text-sm" wire:key="event-{{ $event->id }}">
                    <span class="text-gray-300">{{ $event->description() }}</span>
                    <span class="text-xs text-gray-500">{{ $event->created_at->diffForHumans() }}</span>
                </li>
            @empty
                <li class="py-2 text-sm text-gray-500">{{ __('messages.autopilot_no_activity') }}</li>
            @endforelse
        </ul>
    </section>
</div>
