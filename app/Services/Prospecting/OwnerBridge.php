<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Scoring\LeadScoringService;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reaching the owner through the front desk without writing to a number nobody authorized.
 *
 * The bot gives the front desk a wa.me link to the lead's commercial number, with a short text and
 * the lead's code, to forward to whoever decides. When that person taps it and sends, they are the
 * one who wrote first: their conversation joins the lead, they are taken at their word as the
 * owner (papel_declarado), and their number becomes a contact (origem "ponte_dono") that the
 * resolver will normally pick as the primary. From there the bot sells to them as to any owner.
 *
 * Nothing is sent to the owner before they write; follow-ups to them still need a prospecting
 * permission like anyone else's.
 */
final class OwnerBridge
{
    public const ORIGEM = 'ponte_dono';

    /** No 0/O, 1/I/L: the code may be read aloud or retyped. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const CODE = '/\b(?:c[oó]digo|code)\s*:?\s*([A-Z0-9]{6})\b/iu';

    public function __construct(private readonly LeadEnrichmentService $enrichment) {}

    /**
     * The link the front desk forwards, to the lead's commercial number (the responsible one, else
     * $channel). Null when there is no commercial number with a known phone.
     */
    public function linkFor(Lead $lead, ?WhatsAppChannel $channel = null): ?string
    {
        $target = collect([$lead->canalResponsavel, $channel])
            ->first(fn (?WhatsAppChannel $c) => $c && $c->isCommercial() && $c->empresa_id === $lead->empresa_id
                && Phone::canonical($c->numero, $lead->empresa?->country ?? 'BR'));
        if ($target === null) {
            return null;
        }

        return Phone::waMeLink($target->numero, $lead->empresa?->country ?? 'BR', $this->textFor($lead));
    }

    public function textFor(Lead $lead): string
    {
        return __('autonomy.owner_bridge_text', [
            'empresa' => Str::limit(Str::squish((string) $lead->nome), 40, ''),
            'codigo' => $this->codeFor($lead),
        ], $lead->empresa?->locale ?: null);
    }

    /** The lead's code, issued once. */
    public function codeFor(Lead $lead): string
    {
        for ($attempt = 0; $lead->ponte_codigo === null; $attempt++) {
            $code = collect(range(1, 6))->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])->implode('');
            try {
                // Only where no other request issued one meanwhile.
                if (Lead::whereKey($lead->id)->whereNull('ponte_codigo')->update(['ponte_codigo' => $code]) === 0) {
                    $lead->ponte_codigo = Lead::whereKey($lead->id)->value('ponte_codigo');
                } else {
                    $lead->ponte_codigo = $code;
                }
                $lead->syncOriginalAttribute('ponte_codigo');
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4) {
                    throw $e;
                }
            }
        }

        return $lead->ponte_codigo;
    }

    /**
     * An inbound $message carrying a lead's code, on a commercial number: joins the conversation
     * to that lead as the owner's. Returns the lead, or null when the message carries no live code.
     */
    public function claim(Message $message): ?Lead
    {
        $conversation = $message->conversation;
        if ($message->sender !== 'lead' || !$conversation || $conversation->status === 'blocked'
            || $conversation->whatsappChannel?->isOfficial()
            || !preg_match(self::CODE, (string) $message->message, $match)) {
            return null;
        }

        $lead = Lead::where('empresa_id', $conversation->empresa_id)->where('ponte_codigo', strtoupper($match[1]))
            ->whereIn('source', LeadScoringService::SOURCES)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'descartado'))
            ->first();
        // A conversation that already belongs to another lead stays there.
        if ($lead === null || ($conversation->lead_id !== null && (int) $conversation->lead_id !== (int) $lead->id)
            || ($lead->opted_out_at !== null && !$this->stoppedByAnotherNumber($lead, $conversation))) {
            return null;
        }
        // The front desk's "stop" is for its own number, whose conversation stays blocked.
        $lead->opted_out_at = null;
        $lead->save();

        $conversation->forceFill(['lead_id' => $lead->id, 'papel_declarado' => ContactRoleReader::DONO])->save();

        $e164 = $conversation->telefone_e164;
        if ($e164 !== null && !$lead->contacts()->where('valor_e164', $e164)->whereJsonContains('origens', self::ORIGEM)->exists()) {
            $evidencia = __('autonomy.owner_bridge_evidence', ['codigo' => $lead->ponte_codigo], $lead->empresa?->locale ?: null);
            $this->enrichment->addPhones($lead, [$e164], self::ORIGEM, $evidencia, decisor: true);
        }

        ContactRoleReader::refresh($conversation->refresh(), $lead->refresh());
        Log::info('Owner reached through the front desk link', ['lead_id' => $lead->id, 'conversation_id' => $conversation->id]);

        return $lead;
    }

    /** The stop stays tied to a blocked number of the lead, and it isn't the one writing now. */
    private function stoppedByAnotherNumber(Lead $lead, Conversation $conversation): bool
    {
        $numbers = $lead->contacts()->pluck('valor_e164')->push($lead->telefone_e164)->filter()
            ->reject(fn (string $number) => $number === $conversation->telefone_e164)->all();

        return $conversation->telefone_e164 !== null && Conversation::where('empresa_id', $lead->empresa_id)
            ->where('status', 'blocked')->whereIn('telefone_e164', $numbers)->exists();
    }

    /** Whether this conversation is the owner's, reached through the link. */
    public static function cameThrough(Conversation $conversation, Lead $lead): bool
    {
        return $conversation->telefone_e164 !== null
            && $lead->contacts()->where('valor_e164', $conversation->telefone_e164)->whereJsonContains('origens', self::ORIGEM)->exists();
    }
}
