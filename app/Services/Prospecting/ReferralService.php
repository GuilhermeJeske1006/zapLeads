<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\LeadContactOutcome;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Enrichment\Steps\ContactResolverStep;
use App\Services\Scoring\LeadScoringService;
use App\Support\NomeNormalizer;
use App\Support\Phone;
use Illuminate\Support\Collection;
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
    public function __construct(
        private readonly LeadEnrichmentService $enrichment,
        private readonly ContactResolverStep $resolver,
        private readonly LeadScoringService $scoring,
        private readonly OutreachService $outreach,
    ) {}

    /** An inbound $message, once the opt-out check let it through. */
    public function learnFrom(Message $message, bool $deferCallback = true): void
    {
        $conversation = $message->conversation;
        $e164 = $conversation?->telefone_e164;
        if ($e164 === null || $message->sender !== 'lead') {
            return;
        }

        foreach ($this->leadsOf($conversation, $e164) as $lead) {
            $contact = $lead->contacts()->where('valor_e164', $e164)->first();
            if ($contact === null && $lead->telefone_e164 === $e164 && $lead->contacts()->doesntExist()) {
                // Never enriched: its own phone becomes a contact first, so it can be confirmed.
                $this->enrichment->addPhones($lead, [], $lead->phoneOrigin());
                $contact = $lead->contacts()->where('valor_e164', $e164)->first();
            }

            // The owner wrote: a number they type is theirs to give, not a referral.
            if ($conversation->status !== 'blocked'
                && ($contact?->dono_confirmado_em || $this->confirmOwner($lead, $contact, (string) $conversation->perfil_nome))) {
                continue;
            }

            if ($deferCallback && $conversation->empresa?->bot_ativo
                && (CallbackService::mayRequestCallback((string) $message->message)
                    || \App\Models\ScheduledCallback::where('conversation_id', $conversation->id)->where('status', 'awaiting_details')->exists())) {
                continue;
            }

            // A number said out loud is not one to message: a digit heard wrong reaches a stranger.
            if ($message->type === 'audio') {
                continue;
            }

            $this->readReferral($lead, $e164, $message);
        }
    }

    /** Prospects of the empresa reached at this number (still in the funnel). */
    private function leadsOf(Conversation $conversation, string $e164): Collection
    {
        return Lead::where('empresa_id', $conversation->empresa_id)
            ->whereIn('source', LeadScoringService::SOURCES)
            ->whereNull('opted_out_at')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'descartado'))
            ->where(fn ($q) => $q->where('telefone_e164', $e164)
                ->orWhereHas('contacts', fn ($c) => $c->where('valor_e164', $e164))
                ->when($conversation->lead_id, fn ($q) => $q->orWhere('id', $conversation->lead_id)))
            ->get();
    }

    private function confirmOwner(Lead $lead, ?LeadContact $contact, string $perfil): bool
    {
        if ($contact === null || trim($perfil) === '') {
            return false;
        }

        $names = array_filter([
            $lead->decisor_nome,
            ...$lead->socios()->where(fn ($q) => $q->whereNull('tipo')->orWhere('tipo', '!=', 'pj'))->pluck('nome')->all(),
        ]);
        if (!collect($names)->contains(fn (string $nome) => NomeNormalizer::mesmaPessoa($perfil, $nome))) {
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

    private function readReferral(Lead $lead, string $e164, Message $message): void
    {
        $text = (string) $message->message;
        $region = $lead->empresa?->country ?? 'BR';
        $ours = WhatsAppChannel::where('empresa_id', $lead->empresa_id)->pluck('numero')
            ->map(fn (?string $numero) => Phone::canonical($numero, $region))->filter()->all();

        $phones = array_values(array_diff(Phone::findIn($text, $region, near: $e164), [$e164, ...$ours]));
        if ($phones === []) {
            return;
        }

        $previous = $lead->telefone_e164;
        $evidencia = Phone::display($e164, $region) . ': "' . Str::limit(Str::squish($text), 200) . '"';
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
        $from = $lead->contacts()->where('valor_e164', $e164)->first();
        if ($from && !in_array('indicacao', $from->origens ?? [], true)) {
            LeadContactOutcome::record($from, LeadContactOutcome::EMPRESA);
        }

        Log::info('Referral read from a conversation', ['lead_id' => $lead->id, 'numbers' => count($phones)]);

        $lead->refresh();
        if ($lead->telefone_e164 === $previous || !in_array($lead->telefone_e164, $phones, true) || $lead->lacksProbableWhatsApp()) {
            return;
        }

        try {
            $this->outreach->request($lead, channel: $message->conversation->whatsappChannel, indicacao: true);
        } catch (OutreachException $e) {
            Log::info('No message to the referred contact', ['lead_id' => $lead->id, 'reason' => $e->reason]);
        }
    }
}
