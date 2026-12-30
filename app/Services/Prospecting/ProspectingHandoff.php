<?php

namespace App\Services\Prospecting;

use App\Jobs\DeliverAutomatedReplyJob;
use App\Models\Conversation;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Notifications\ProspectNeedsYou;
use App\Services\Autopilot\IncidentService;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Handoff\HandoffService;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The playbook's handover: one case per conversation with everything the person needs, sent to the
 * sales or support number configured for the empresa, the contact told where to go and the bot
 * paused. A destination that can't be reached leaves the case open and alerts the team.
 */
final class ProspectingHandoff
{
    /** Playbook reason => HandoffCase reason. "suporte" is the only one that goes to support. */
    public const MOTIVOS = [
        'demonstracao' => 'demonstracao',
        'vendedor'     => 'pedido_humano',
        'negociacao'   => 'negociacao',
        'sem_fonte'    => 'duvida_sem_fonte',
        'suporte'      => 'diagnostico_tecnico',
        'erro'         => 'erro_repetido',
    ];

    /** The contact's own away message or greeting: nobody is asking anything. */
    private const AUTOMATIC = '/\b(agradece(mos)?|obrigad[oa] (pelo|por) (seu |o )?contato|bem.?vind[oa]s?|mensagem autom[aá]tica|hor[aá]rio de (atendimento|funcionamento)|(responderemos|retornaremos|atenderemos) (em breve|assim que))\b/iu';

    /** Only closes the subject ("ok", "obrigado", "👍"): the one answer is kept for when they ask. */
    private const CLOSER = '/^\W*(?:(?:ok(?:ay)?|certo|beleza|blz|show|t[aá] (?:bom|ok|certo)|combinado|perfeito|entendi|muito obrigad[oa]|obrigad[oa]|obg|valeu|vlw|gracias|vale|listo|de acuerdo)\b\W*)*$/iu';

    public function __construct(
        private readonly HandoffService $cases,
        private readonly OwnerWhatsAppNotifier $notifier,
        private readonly PlaybookConversation $talk,
    ) {}

    /**
     * What a decision does. A demo asked without a day or period first gets the question: the task
     * exists from now on (silence doesn't lose it) and the bot stays one more turn.
     *
     * @param  array{motivo: string, preferencia: ?string, resumo: ?string}  $decision
     * @return array{message: string, handing_over: bool, case: ?HandoffCase}
     */
    public function apply(Conversation $conversation, Lead $lead, ProspectingPlaybook $playbook, array $decision): array
    {
        $motivo = $decision['motivo'];
        $preferencia = $decision['preferencia'] ?? null;
        $locale = $conversation->empresa->locale ?: 'pt_BR';

        if ($motivo === 'demonstracao' && $preferencia === null && !$this->talk->awaitingDay($conversation)) {
            $this->talk->remember($conversation, [
                'demo' => PlaybookConversation::DEMO_ASKED, 'pediu_demo' => true, 'proximo_passo' => 'Pedir dia e período para a demonstração.',
            ]);
            $resumo = 'Pediu demonstração; dia e período ainda não informados.';
            $case = $this->cases->open($conversation, self::MOTIVOS[$motivo], $resumo, $lead);
            if ($case) {
                $this->record($case, $conversation, $lead, $playbook, $motivo, $resumo);
                // The seller knows from the start: silence after the question doesn't hide the request.
                $this->notify($case, $conversation, $lead, $playbook);
            }

            return [
                'message' => __($case ? 'conversation.demo_preference' : 'conversation.failed', [], $locale),
                'handing_over' => false,
                'case' => $case,
            ];
        }

        $demo = $motivo === 'demonstracao';
        // Any other reason ends the wait for a day; a preference already said is kept.
        $this->talk->remember($conversation, [
            ...array_filter([
                'preferencia'   => $preferencia,
                'pediu_demo'    => $demo,
                'proximo_passo' => $demo ? 'Aguardando confirmação do vendedor.' : null,
            ]),
            'demo' => $demo ? PlaybookConversation::DEMO_WAITING : null,
        ]);

        $conversation->requestHuman();
        $case = $this->cases->open($conversation, self::MOTIVOS[$motivo], $decision['resumo'] ?? null, $lead);
        if (!$case) {
            return ['message' => __('conversation.failed', [], $locale), 'handing_over' => true, 'case' => null];
        }
        $this->record($case, $conversation, $lead, $playbook, $motivo, $decision['resumo'] ?? null);
        $this->mailOwner($conversation, $lead);
        $this->notify($case, $conversation, $lead, $playbook);
        // Without a day or period there is no preference to say was noted.
        $said = $demo && empty($this->talk->state($conversation)['preferencia']) ? 'vendedor' : $motivo;

        return ['message' => $this->contactText($case, $conversation, $playbook, $said), 'handing_over' => true, 'case' => $case];
    }

    /**
     * The contact wrote again after being passed on: once per case, they read that the person was
     * told. Only when that is true (the notice left) and nobody took the case or the conversation.
     */
    public function acknowledgeWaiting(Message $message): void
    {
        $conversation = $message->conversation->refresh();
        $empresa = $conversation->empresa;
        if (!$empresa->bot_ativo || $conversation->automation_mode !== 'awaiting_human' || !$conversation->botMayReply(true)
            || !ProspectingPlaybook::forConversation($conversation) || $conversation->lead?->isOptedOut()
            || preg_match(self::AUTOMATIC, (string) $message->message)
            || preg_match(self::CLOSER, trim((string) $message->message))) {
            return;
        }

        $reply = DB::transaction(function () use ($conversation, $empresa): ?Message {
            $case = HandoffCase::whereKey($conversation->handoff_case_id)->where('status', HandoffCase::ABERTO)->lockForUpdate()->first();
            $details = (array) $case?->detalhes;
            if (!$case || empty($details['notificado_em']) || !empty($details['espera_respondida_em'])) {
                return null;
            }
            $case->update(['detalhes' => [...$details, 'espera_respondida_em' => now()->toIso8601String()]]);
            $key = $case->destino === ProspectingPlaybook::SUPPORT ? 'handoff_waiting_support' : 'handoff_waiting_sales';

            return Message::create([
                'conversation_id'        => $conversation->id,
                'sender'                 => 'user',
                'message'                => __("conversation.{$key}", [], $empresa->locale ?: 'pt_BR'),
                'type'                   => 'text',
                'status'                 => 'sending',
                'ai_generated'           => true,
                'automation_reply_state' => DeliverAutomatedReplyJob::QUEUED,
                'automation_purpose'     => 'handover',
            ]);
        });

        if ($reply) {
            DeliverAutomatedReplyJob::dispatch($reply->id)->afterCommit();
        }
    }

    /** The single task: who takes it, who the contact is and what was said. */
    private function record(HandoffCase $case, Conversation $conversation, Lead $lead, ProspectingPlaybook $playbook, string $motivo, ?string $resumo = null): void
    {
        $destino = $motivo === 'suporte' ? ProspectingPlaybook::SUPPORT : ProspectingPlaybook::SALES;
        $state = $this->talk->state($conversation);
        $details = array_merge((array) $case->detalhes, array_filter([
            'responsavel'   => $playbook->phone($destino),
            'contato'       => $conversation->telefone_e164 ?: $conversation->telefone,
            'nome'          => $lead->nome,
            'dificuldade'   => $state['dificuldade'] ?? null,
            'modulo'        => $state['modulo'] ?? null,
            'objecao'       => $state['objecao'] ?? null,
            'preferencia'   => $state['preferencia'] ?? null,
            'proximo_passo' => $state['proximo_passo'] ?? null,
        ]));
        // A later reason doesn't erase that a demo was asked, nor what the case was opened for.
        if ($motivo === 'demonstracao') {
            $details['demo_pedida'] ??= now()->toIso8601String();
        }
        if ($case->motivo && $case->motivo !== self::MOTIVOS[$motivo]) {
            $details['motivos_anteriores'] = array_values(array_unique([...($details['motivos_anteriores'] ?? []), $case->motivo]));
        }

        $locale = $conversation->empresa->locale ?: 'pt_BR';
        $lines = [__("handoff.destino_{$destino}", [], $locale)];
        foreach (['dificuldade', 'modulo', 'objecao', 'preferencia', 'proximo_passo'] as $key) {
            if (!empty($details[$key])) {
                $lines[] = __("handoff.detalhe_{$key}", [], $locale) . ': ' . $details[$key];
            }
        }
        $last = $conversation->messages()->where('sender', 'lead')->whereNotNull('message')->latest('id')->value('message');
        if ($last) {
            $lines[] = '“' . mb_substr($last, 0, 300) . '”';
        }
        if ($resumo) {
            array_splice($lines, 1, 0, [$resumo]);
        }

        $case->update([
            'destino'  => $destino,
            'detalhes' => $details,
            'motivo'   => self::MOTIVOS[$motivo],
            'resumo'   => implode("\n", $lines),
        ]);
    }

    private function mailOwner(Conversation $conversation, Lead $lead): void
    {
        $empresa = $conversation->empresa;
        if (Cache::add("prospect_needs_human:{$conversation->id}", true, now()->addHours(12))) {
            $empresa->user?->notify((new ProspectNeedsYou($lead, ProspectNeedsYou::HUMAN, conversationId: $conversation->id))->locale($empresa->locale ?: 'pt_BR'));
        }
    }

    /** Once per destination, reason and preference: a retry only sends what never left. */
    private function notify(HandoffCase $case, Conversation $conversation, Lead $lead, ProspectingPlaybook $playbook): void
    {
        $empresa = $conversation->empresa;
        $details = (array) $case->detalhes;
        $key = implode('|', [$case->destino, $case->motivo, $details['preferencia'] ?? '']);
        if (($details['notificado_chave'] ?? null) === $key) {
            return;
        }

        $locale = $empresa->locale ?: 'pt_BR';
        $phone = $playbook->phone($case->destino);
        $sent = $phone !== null && $this->notifier->sendTo($empresa, $phone, implode("\n", [
            __('handoff.team_header', ['protocolo' => $case->protocolo, 'motivo' => __("handoff.motivo_{$case->motivo}", [], $locale)], $locale),
            "{$lead->nome}: " . ($conversation->telefone_e164 ?: $conversation->telefone),
            $case->resumo,
            __('operations.wa_human_link', ['url' => route('chat.index', ['conversation' => $conversation->id])], $locale),
        ]));

        if ($sent) {
            $case->update(['detalhes' => [...array_diff_key($details, ['falha' => 1]), 'notificado_destino' => $case->destino, 'notificado_chave' => $key, 'notificado_em' => now()->toIso8601String()]]);

            return;
        }

        $case->update(['detalhes' => [...$details, 'falha' => $phone === null ? 'sem_destino' : 'envio']]);
        app(IncidentService::class)->open($empresa, "handoff_destino:{$case->id}", ['conversation_id' => $conversation->id, 'protocolo' => $case->protocolo]);
        $this->notifier->notifyHumanNeeded($empresa, $conversation, $lead, "{$case->protocolo} " . __('operations.incident_handoff_destino', [], $locale));
    }

    /** What the contact reads. Never a promise that the history moves to the other number. */
    private function contactText(HandoffCase $case, Conversation $conversation, ProspectingPlaybook $playbook, string $motivo): string
    {
        $locale = $conversation->empresa->locale ?: 'pt_BR';
        $key = match ($motivo) {
            'demonstracao' => 'conversation.handoff_demo',
            'suporte'      => 'conversation.handoff_support',
            default        => 'conversation.handoff_sales',
        };
        $link = ($phone = $playbook->phone($case->destino)) ? Phone::waMeLink($phone) : null;

        return $link
            ? __($key, ['protocolo' => $case->protocolo, 'link' => $link], $locale)
            : __("{$key}_no_contact", ['protocolo' => $case->protocolo], $locale);
    }
}
