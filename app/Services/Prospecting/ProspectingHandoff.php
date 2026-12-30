<?php

namespace App\Services\Prospecting;

use App\Jobs\AutoRespondJob;
use App\Jobs\DeliverAutomatedReplyJob;
use App\Models\Conversation;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Notifications\ProspectNeedsYou;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\Agents\ReplyExecutionPolicy;
use App\Support\AutomaticReply;
use App\Services\Autopilot\IncidentService;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Handoff\HandoffService;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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

    /** Only closes the subject ("ok", "obrigado", "👍"): the one answer is kept for when they ask. */
    private const CLOSER = '/^\W*(?:(?:ok(?:ay)?|obrigad[oa] (?:pelo|por) (?:o )?(?:seu )?contato|agrade[cç]o (?:o )?(?:seu )?contato|certo|beleza|blz|show|t[aá] (?:bom|ok|certo)|combinado|perfeito|entendi|muito obrigad[oa]|obrigad[oa]|obg|valeu|vlw|gracias|vale|listo|de acuerdo)\b\W*)*$/iu';

    /** Giving up after the handover (accent-free text, and no question in it). */
    private const REFUSAL = '/\b(?:nao tenho (?:mais )?interesse|sem interesse|desisto|desisti|deixa (?:pra la|quieto)|nao precisa mais|no me interesa|sin interes|ya no quiero|no quiero(?: nada)?$'
        . '|nao quero(?: mais)?(?=$|[,.!]| obrigad| nada| isso| esse| o sistema| saber))'
        // "sem interesse em totem" refuses one item, not us.
        . '(?! (?:em|no|na|nos|nas|de|do|da|o|a) (?!(?:momento|nada|sistema|servico|voces|vcs|isso|proposta|contratar|agora)\b))/';

    /** Picking what they do want after saying no to something: the sale goes on. */
    private const STILL_BUYING = '/\b(?:so (?:quero|preciso|o|a|do|da)|quero (?:so|saber|apenas)|somente|apenas|quanto|fecha|mas (?:quero|o|a)|isso de)\b/';

    /** Something the data may answer: a "?" or how a question starts when typed without one. */
    private const ASKS = '/\?|^(?:(?:e|mas|oi|entao|ai)[, ]+)*(?:como|quanto|quando|onde|qual|quais|quem|por que|porque|o que|que horas|tem |voces|vcs|posso|da pra|serve|precisa|e golpe|isso e|cade|como faco|cuanto|donde)\b|\b(?:golpe|me cadastrei|fiz o cadastro|ja cadastrei)\b/';

    /** Answers given to one waiting contact, so a chatty or automatic number doesn't spend without end. */
    private const MAX_ANSWERS_WAITING = 5;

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
        $locale = $this->contactLocale($conversation);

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
     * The contact wrote again after being passed on, and nobody took the case or the conversation.
     * A refusal is acknowledged and told to the seller; a question the data answers is answered;
     * anything else gets, once per case and only when the notice really left, "já avisei".
     */
    public function acknowledgeWaiting(Message $message): void
    {
        $conversation = $message->conversation->refresh();
        $empresa = $conversation->empresa;
        $text = trim((string) $message->message);
        if (!$empresa->bot_ativo || $conversation->automation_mode !== 'awaiting_human' || !$conversation->botMayReply(true)
            || !ProspectingPlaybook::forConversation($conversation) || $conversation->lead?->isOptedOut()
            || AutomaticReply::is($text) || PlaybookConversation::saysNothing($text) || preg_match(self::CLOSER, $text)) {
            return;
        }
        $case = HandoffCase::whereKey($conversation->handoff_case_id)->where('status', HandoffCase::ABERTO)->first();
        if (!$case) {
            return;
        }

        $input = Str::lower(Str::ascii(Str::squish($text)));
        if (!str_contains($input, '?') && preg_match(self::REFUSAL, $input) && !preg_match(self::STILL_BUYING, $input)) {
            $this->closeOnRefusal($conversation, $case);

            return;
        }
        if (preg_match(self::ASKS, $input) && $this->answerWaiting($conversation, $case, $message)) {
            return;
        }
        $this->noticeOnce($conversation);
    }

    /** "Não tenho interesse" while waiting: a polite close, and the person is told not to insist. */
    private function closeOnRefusal(Conversation $conversation, HandoffCase $case): void
    {
        $details = (array) $case->detalhes;
        if (!empty($details['recusou_em'])) {
            return;
        }
        $empresa = $conversation->empresa;
        $note = __('handoff.refused_waiting', [], $empresa->locale ?: 'pt_BR');
        $case->update([
            'detalhes' => [...$details, 'recusou_em' => now()->toIso8601String(), 'proximo_passo' => $note],
            'resumo'   => trim($case->resumo . "\n" . $note),
        ]);
        $this->talk->remember($conversation, ['proximo_passo' => $note, 'demo' => null]);
        if (!empty($details['notificado_em']) && ($phone = ProspectingPlaybook::forConversation($conversation)?->phone($case->destino))) {
            $this->notifier->sendTo($empresa, $phone, "{$case->protocolo}: {$note}");
        }
        $this->say($conversation, __('conversation.declined', [], $this->contactLocale($conversation)));
    }

    /**
     * Answers a question with the same rules as any reply; no new handover, no time, no promise.
     * False when there is nothing safe to say.
     */
    private function answerWaiting(Conversation $conversation, HandoffCase $case, Message $message): bool
    {
        $details = (array) $case->detalhes;
        $answered = (int) ($details['respostas_na_espera'] ?? 0);
        if ($answered >= self::MAX_ANSWERS_WAITING || app(ReplyExecutionPolicy::class)->haltReason($conversation->empresa)
            || $conversation->messages()->where('ai_generated', true)->where('created_at', '>', now()->subDay())->count() >= AutoRespondJob::DAILY_LIMIT) {
            return false;
        }

        try {
            $playbook = ReplyPlaybook::for($conversation);
            $reply = $playbook ? app(AIService::class)->conduzirProspeccao($conversation, $playbook,
                "Este contato já foi passado para uma pessoa da equipe (protocolo {$case->protocolo}) e está esperando. Responda só ao que ele perguntou agora, com os dados, em uma ou duas frases e com honestidade: "
                . 'se perguntar se é robô, você é a assistente virtual; se desconfiar de golpe, diga quem é a empresa e por que escreveu. Não repasse de novo (destino "nenhum"), não combine nem prometa horário ou prazo, e não invente. Se os dados não respondem, devolva a mensagem vazia.') : null;
        } catch (\Throwable $e) {
            Log::warning('Waiting contact not answered', ['conversation_id' => $conversation->id, 'error_class' => $e::class]);

            return false;
        }
        if ($reply['pediu_parar'] ?? false) {
            app(InboundMessageService::class)->stop($conversation);

            return true;
        }
        $answer = trim((string) (($reply['destino'] ?? 'nenhum') === 'nenhum' ? ($reply['mensagem'] ?? '') : ($reply['resposta'] ?? '')));
        // A new question the data doesn't answer: say once who confirms it, if that person was told.
        $confirms = $answer === '' && $reply !== null && ($reply['etapa'] ?? null) !== 'automatica' && !empty($details['notificado_em']) && empty($details['confirma_dito_em']);
        if ($confirms) {
            $answer = __($case->destino === ProspectingPlaybook::SUPPORT ? 'conversation.handoff_confirms_support' : 'conversation.handoff_confirms_sales',
                [], $this->contactLocale($conversation));
        }
        if ($answer === '') {
            return false;
        }
        // Written meanwhile: that message is answered by its own job.
        if ($conversation->messages()->where('sender', 'lead')->where('id', '>', $message->id)->exists()) {
            return true;
        }
        $conversation->refresh();
        if ($conversation->automation_mode !== 'awaiting_human' || !$conversation->botMayReply(true)) {
            return true;
        }
        $case->update(['detalhes' => [
            ...(array) $case->fresh()->detalhes, 'respostas_na_espera' => $answered + 1,
            ...($confirms ? ['confirma_dito_em' => now()->toIso8601String()] : []),
        ]]);
        $this->say($conversation, $answer, $message->id);

        return true;
    }

    private function noticeOnce(Conversation $conversation): void
    {
        $locale = $this->contactLocale($conversation);
        $key = DB::transaction(function () use ($conversation): ?string {
            $case = HandoffCase::whereKey($conversation->handoff_case_id)->where('status', HandoffCase::ABERTO)->lockForUpdate()->first();
            $details = (array) $case?->detalhes;
            if (!$case || empty($details['notificado_em']) || !empty($details['espera_respondida_em'])) {
                return null;
            }
            $case->update(['detalhes' => [...$details, 'espera_respondida_em' => now()->toIso8601String()]]);

            return $case->destino === ProspectingPlaybook::SUPPORT ? 'handoff_waiting_support' : 'handoff_waiting_sales';
        });

        if ($key) {
            $this->say($conversation, __("conversation.{$key}", [], $locale));
        }
    }

    /** A message of the bot while the conversation waits for a person. */
    private function say(Conversation $conversation, string $text, ?int $replyTo = null): void
    {
        $attributes = [
            'conversation_id'        => $conversation->id,
            'sender'                 => 'user',
            'message'                => $text,
            'type'                   => 'text',
            'status'                 => 'sending',
            'ai_generated'           => true,
            'automation_reply_state' => DeliverAutomatedReplyJob::QUEUED,
            'automation_purpose'     => 'handover',
        ];
        $reply = $replyTo === null
            ? Message::create($attributes)
            : Message::firstOrCreate(['reply_to_message_id' => $replyTo], $attributes);
        if ($reply->wasRecentlyCreated) {
            DeliverAutomatedReplyJob::dispatch($reply->id)->afterCommit();
        }
    }

    /** Fixed texts follow a contact who writes in Spanish, whatever the empresa's language. */
    private function contactLocale(Conversation $conversation): string
    {
        $last = (string) $conversation->messages()->where('sender', 'lead')->whereNotNull('message')->latest('id')->value('message');

        return preg_match('/[¿¡ñ]|\b(?:hola|gracias|quiero|interesa|cu[aá]nto|usted(?:es)?|buenos d[ií]as|buenas (?:tardes|noches))\b/iu', $last)
            ? 'es' : ($conversation->empresa->locale ?: 'pt_BR');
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
        foreach (['dificuldade', 'modulo', 'objecao', 'preferencia', 'proximo_passo', 'email'] as $key) {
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
        $locale = $this->contactLocale($conversation);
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
