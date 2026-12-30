<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\LeadContactOutcome;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Models\WhatsAppChannel;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Enrichment\Steps\ContactResolverStep;
use App\Services\Handoff\HandoffService;
use App\Services\Scoring\LeadScoringService;
use App\Support\NomeNormalizer;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What a prospect's reply tells about who the owner is:
 *
 * - The owner wrote: the WhatsApp profile name of the number matches the decision maker or a
 *   partner from the registry. The number gets confidence 100 and the lead "dono confirmado".
 * - The team passed another number on (typed, or a contact card): it becomes a contact with
 *   origem "indicacao", is checked on WhatsApp and scored with the others. When it becomes the
 *   lead's primary, the first message to it goes to the review queue (nothing goes out unreviewed).
 *
 * Both are recorded by source (LeadContactOutcome), to tune config/enrichment.php with how often
 * each source really led to the owner.
 */
class ReferralService
{
    /** A business account's automatic greeting or away message (normalized text). */
    private const AUTOMATIC = '/\b(?:bem vind[oa]s?|agradece(?:mos)?|obrigad[oa] (?:pelo|por) (?:seu |o )?contato|horario de (?:atendimento|funcionamento)|faca (?:ja )?(?:o )?seu pedido|pedidos? (?:pelo|pelos|apenas|somente)|nosso (?:cardapio|delivery)|(?:responderemos|retornaremos|atenderemos) (?:em breve|assim que)|mensagem automatica)\b/';

    /** Someone is being pointed to: even in a greeting, the number is meant for us. */
    private const POINTS_TO_SOMEONE = '/\b(?:(?:o|a) (?:dono|dona|responsavel|gerente|proprietari[oa]|soci[oa])|falar? com (?:o|a|ele|ela)|com (?:ele|ela)|(?:numero|contato|whats|whatsapp|zap) del[ea])\b/';

    /** Words that say the number is the owner's (normalized text). */
    private const OWNER_WORD = '/\b(?:don[oa]s?|proprietari[oa]|soci[oa]|patrao|patroa|chefe|duen[oa])\b/';

    /** Someone who works for the business and doesn't decide for it. */
    private const NOT_THE_OWNER = '/\b(?:contador(?:a)?|contabilidade|entregador(?:a|es)?|motoboy|motoqueiro|fornecedor(?:a)?|suporte)\b/';

    /** Another line of the business, or a number that is no phone line at all. */
    private const ANOTHER_LINE = '/\b(?:delivery|tele ?entrega|pedidos?|reservas?|fixo|sac|financeiro|pix|protocolo|cnpj|(?:da|do) (?:loja|pizzaria|restaurante|lanchonete|empresa)|sem interesse|nao (?:temos|tenho) interesse)\b/';

    /** Who to talk to about it, when no owner word is used. */
    private const HANDLES_IT = '/\b(?:cuida|decide|resolve|gerente|responsavel)\b/';

    public function __construct(
        private readonly LeadEnrichmentService $enrichment,
        private readonly ContactResolverStep $resolver,
        private readonly LeadScoringService $scoring,
        private readonly OutreachService $outreach,
        private readonly ContactPermissionService $permissions,
    ) {}

    /** An inbound $message, once the opt-out check let it through. */
    public function learnFrom(Message $message, bool $deferCallback = true): void
    {
        $conversation = $message->conversation;
        $e164 = $conversation?->telefone_e164;
        // A hidden number (lid:/bsuid:) passes the owner's on too: the conversation says whose lead it is.
        if ($message->sender !== 'lead' || !$conversation || ($e164 === null && !$conversation->lead_id)) {
            return;
        }

        foreach ($this->leadsOf($conversation, $e164) as $lead) {
            $this->skipDraftTo($lead, $e164);
            // Never query a null number: it would match every contact without one.
            $contact = $e164 === null ? null : $lead->contacts()->where('valor_e164', $e164)->first();
            if ($e164 !== null && $contact === null && $lead->telefone_e164 === $e164 && $lead->contacts()->doesntExist()) {
                // Never enriched: its own phone becomes a contact first, so it can be confirmed.
                $this->enrichment->addPhones($lead, [], $lead->phoneOrigin());
                $contact = $lead->contacts()->where('valor_e164', $e164)->first();
            }

            // The owner wrote: a number they type is theirs to give, not a referral.
            if ($conversation->status !== 'blocked'
                && ($contact?->dono_confirmado_em || $this->confirmOwner($lead, $contact, (string) $conversation->perfil_nome))) {
                continue;
            }
            // Someone who said they are the owner passes a number on only by pointing at somebody.
            if ($conversation->papel_declarado === ContactRoleReader::DONO && !$this->pointsToSomeone((string) $message->message, $lead)) {
                continue;
            }

            // A number said out loud is not one to message: a digit heard wrong reaches a stranger.
            if ($message->type === 'audio') {
                continue;
            }

            // The number is always kept. With time words around it, only the message to it waits
            // until the bot's reply has read whether a callback was asked (release()).
            $this->readReferral($lead, $e164, $message, $deferCallback && $this->holdsFor($conversation, (string) $message->message));
        }
    }

    /**
     * The bot has answered the conversation: the first messages held back by time words go to the
     * review queue, unless a callback was scheduled, which then takes care of that person.
     */
    public function release(Conversation $conversation, bool $callbackForOther = false): void
    {
        foreach ((array) Cache::pull(self::heldKey($conversation)) as $leadId => $phone) {
            $lead = Lead::where('empresa_id', $conversation->empresa_id)->whereNull('opted_out_at')->find($leadId);
            if (!$callbackForOther && $lead && $lead->telefone_e164 === $phone) {
                $this->requestFirstMessage($lead, $conversation);
            }
        }
    }

    /** True when a phone was passed but none may be the owner's (an accountant, the delivery line). */
    public function refusedNumber(Lead $lead, string $text, ?string $from = null): bool
    {
        $mentions = collect(Phone::mentionsIn($text, $lead->empresa?->country ?? 'BR', near: $from ?? $lead->telefone_e164))
            ->reject(fn (array $mention) => $mention['e164'] === $from);

        return $mentions->isNotEmpty() && $mentions->doesntContain(fn (array $mention) => $this->mayBeTheOwners($mention, $lead));
    }

    /** Only while the bot is going to answer now: nothing else would let the message go. */
    private function holdsFor(Conversation $conversation, string $text): bool
    {
        $empresa = $conversation->empresa;
        if (!$empresa?->bot_ativo || !$conversation->botMayReply() || !($empresa->piloto_ativo || self::inBotHours($empresa))) {
            return false;
        }

        return CallbackService::mayRequestCallback($text)
            || ScheduledCallback::where('conversation_id', $conversation->id)->where('status', 'awaiting_details')->exists();
    }

    private static function inBotHours(Empresa $empresa): bool
    {
        if (!$empresa->bot_horario_inicio || !$empresa->bot_horario_fim) {
            return true;
        }
        $now = now($empresa->timezone ?: config('app.timezone'))->format('H:i:s');

        return $now >= $empresa->bot_horario_inicio && $now <= $empresa->bot_horario_fim;
    }

    private static function heldKey(Conversation $conversation): string
    {
        return "referral_held:{$conversation->id}";
    }

    /** The referred person wrote first: the cold "your team gave me your contact" no longer fits. */
    private function skipDraftTo(Lead $lead, ?string $e164): void
    {
        if ($e164 === null || $lead->telefone_e164 !== $e164) {
            return;
        }
        OutreachDraft::where('lead_id', $lead->id)->where('indicacao', true)
            ->whereIn('status', ['generating', 'draft', 'approved', 'failed'])->get()
            ->each(function (OutreachDraft $draft): void {
                if ($draft->status === 'generating') {
                    $draft->update(['status' => 'skipped']);

                    return;
                }
                $this->outreach->skip($draft);
            });
    }

    private function requestFirstMessage(Lead $lead, Conversation $conversation): void
    {
        if ($lead->lacksProbableWhatsApp()) {
            return;
        }
        // Without a permission the draft could never be approved: the team is told why instead.
        if ($this->permissions->blocks($lead->empresa_id, $lead->telefone_e164)) {
            app(HandoffService::class)->open($conversation, 'outro',
                'Passaram o número de quem decide, mas não há permissão para a primeira mensagem. Peça que essa pessoa escreva pelo link ou registre a permissão.', $lead);

            return;
        }

        try {
            $this->outreach->request($lead, channel: $conversation->whatsappChannel, indicacao: true);
        } catch (OutreachException $e) {
            Log::info('No message to the referred contact', ['lead_id' => $lead->id, 'reason' => $e->reason]);
        }
    }

    /** Prospects of the empresa reached at this number (still in the funnel). */
    private function leadsOf(Conversation $conversation, ?string $e164): Collection
    {
        return Lead::where('empresa_id', $conversation->empresa_id)
            ->whereIn('source', LeadScoringService::SOURCES)
            ->whereNull('opted_out_at')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'descartado'))
            ->where(fn ($q) => $e164 === null
                ? $q->where('id', $conversation->lead_id)
                : $q->where('telefone_e164', $e164)
                    ->orWhereHas('contacts', fn ($c) => $c->where('valor_e164', $e164))
                    ->when($conversation->lead_id, fn ($q) => $q->orWhere('id', $conversation->lead_id)))
            ->get();
    }

    private function confirmOwner(Lead $lead, ?LeadContact $contact, string $perfil): bool
    {
        if ($contact === null || trim($perfil) === '') {
            return false;
        }

        if (!collect(ContactRoleReader::ownerNames($lead))->contains(fn (string $nome) => NomeNormalizer::mesmaPessoa($perfil, $nome))) {
            return false;
        }

        // Before the new score: the outcome keeps what the sources made of the number.
        LeadContactOutcome::record($contact, LeadContactOutcome::DONO);

        $contact->update(['dono_confirmado_em' => now(), 'provavel_decisor' => true]);
        $lead->dono_confirmado_em ??= now();
        $this->resolver->rescore($lead);
        $this->scoring->score($lead);
        $lead->save();

        Log::info('Lead owner confirmed by WhatsApp profile name', ['lead_id' => $lead->id, 'lead_contact_id' => $contact->id]);

        return true;
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }

    private function pointsToSomeone(string $text, Lead $lead): bool
    {
        $normalized = self::normalize($text);
        if (preg_match(self::OWNER_WORD, $normalized) || preg_match(self::POINTS_TO_SOMEONE, $normalized)
            || preg_match(self::HANDLES_IT, $normalized)) {
            return true;
        }

        $names = collect(ContactRoleReader::ownerNames($lead))
            ->map(fn (string $name) => Str::before(self::normalize($name).' ', ' '))
            ->filter(fn (string $name) => strlen($name) > 2);

        return $names->contains(fn (string $name) => (bool) preg_match('/\b'.$name.'\b/', $normalized));
    }

    /**
     * Whether what was written around a number allows it to be the owner's: "o delivery é no ..." or
     * "é o contador: ..." don't. The words before it count; without any that tell, the ones after.
     */
    private function mayBeTheOwners(array $mention, Lead $lead): bool
    {
        $tells = fn (string $words) => preg_match(self::NOT_THE_OWNER, self::normalize($words))
            || preg_match(self::ANOTHER_LINE, self::normalize($words))
            || $this->pointsToSomeone($words, $lead);
        $context = $tells($mention['before']) ? $mention['before'] : $mention['after'];
        $normalized = self::normalize($context);

        if (preg_match(self::OWNER_WORD, $normalized)) {
            return true;
        }
        if (preg_match(self::NOT_THE_OWNER, $normalized)) {
            return false;
        }

        return !preg_match(self::ANOTHER_LINE, $normalized) || $this->pointsToSomeone($context, $lead);
    }

    private function readReferral(Lead $lead, ?string $e164, Message $message, bool $hold): void
    {
        $text = (string) $message->message;
        $normalized = self::normalize($text);
        // "Faça seu pedido pelo ..." is the delivery line, not the owner.
        if (preg_match(self::AUTOMATIC, $normalized) && !preg_match(self::POINTS_TO_SOMEONE, $normalized)) {
            return;
        }

        $region = $lead->empresa?->country ?? 'BR';
        $mentioned = collect(Phone::mentionsIn($text, $region, near: $e164 ?? $lead->telefone_e164))
            ->filter(fn (array $mention) => $this->mayBeTheOwners($mention, $lead))
            ->pluck('e164')->unique()->all();
        $phones = array_values(array_diff($mentioned, [$e164, ...$this->ourNumbers($message->conversation, $region)]));
        if ($phones === []) {
            return;
        }

        $previous = $lead->telefone_e164;
        $author = Phone::display($e164, $region) ?? ($message->conversation->nome_contato ?: 'WhatsApp');
        $evidencia = $author . ': "' . Str::limit(Str::squish($text), 200) . '"';
        $this->enrichment->addPhones($lead, $phones, 'indicacao', $evidencia, decisor: true);

        $context = [
            'conversation_id' => $message->conversation_id,
            'message_id' => $message->id,
            'empresa_indicadora' => $lead->nome,
            'historico' => $message->conversation->messages()
                ->where('id', '<=', $message->id)->latest('id')->limit(12)->get()
                ->reverse()->values()->map(fn (Message $item) => [
                    'autor' => $item->sender === 'lead' ? 'contato_anterior' : 'nossa_empresa',
                    'mensagem' => Str::limit((string) $item->message, 2000),
                ])->all(),
        ];
        foreach ($lead->contacts()->whereIn('valor_e164', $phones)->get() as $referredContact) {
            // Retries keep the original handoff rather than replacing its history.
            if ($referredContact->indicacao_contexto === null) {
                $referredContact->update(['indicacao_contexto' => $context]);
            }
        }

        // The number that answered passed someone else's on: it is the company's. A referred
        // number giving another one says nothing about its own source.
        $from = $e164 === null ? null : $lead->contacts()->where('valor_e164', $e164)->first();
        if ($from && !in_array('indicacao', $from->origens ?? [], true)) {
            LeadContactOutcome::record($from, LeadContactOutcome::EMPRESA);
        }

        Log::info('Referral read from a conversation', ['lead_id' => $lead->id, 'numbers' => count($phones)]);

        $lead->refresh();
        if ($lead->telefone_e164 === $previous || !in_array($lead->telefone_e164, $phones, true)) {
            return;
        }

        if ($hold) {
            $key = self::heldKey($message->conversation);
            Cache::put($key, [$lead->id => $lead->telefone_e164] + (array) Cache::get($key), now()->addDays(7));

            return;
        }

        $this->requestFirstMessage($lead, $message->conversation);
    }

    /**
     * The empresa's own numbers and any we wrote in this conversation (the sales or support number of
     * a handover): quoted back by the contact, none is a referral.
     *
     * @return list<string>
     */
    private function ourNumbers(Conversation $conversation, string $region): array
    {
        $empresa = $conversation->empresa;

        return WhatsAppChannel::where('empresa_id', $conversation->empresa_id)->pluck('numero')
            ->push($empresa?->notificar_dono_telefone)
            ->push($empresa?->playbook_prospeccao['vendas_telefone'] ?? null)
            ->push($empresa?->playbook_prospeccao['suporte_telefone'] ?? null)
            ->map(fn (?string $numero) => Phone::canonical($numero, $region))
            ->merge($conversation->messages()->where('sender', '!=', 'lead')->latest('id')->limit(50)->pluck('message')
                ->flatMap(fn (?string $sent) => Phone::findIn((string) $sent, $region)))
            ->filter()->unique()->values()->all();
    }
}
