<?php

namespace App\Services\Enrichment\Steps;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Services\Enrichment\ContactScorer;
use App\Services\Enrichment\ContactSignal;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\EnrichmentStep;
use App\Services\Prospecting\LeadQuality;
use Illuminate\Support\Collection;

/**
 * Turns what the steps found into lead_contacts and picks the primary contact: the number with
 * WhatsApp most likely to be the owner's (ContactScorer). It becomes leads.telefone; the original
 * number stays in lead_contacts. Contacts found in earlier runs and not seen now are kept, and
 * scored again with them.
 *
 * leads.estrategia: "direto" when the primary is probably the owner's (enrichment.direto),
 * "pedir_indicacao" when it is the company's (ask there for the owner), null without a WhatsApp.
 */
class ContactResolverStep implements EnrichmentStep
{
    /** Confidence of non-phone contacts, by where they were published. */
    private const OTHER_CONFIDENCE = ['website' => 80, 'cnpj_receita' => 60, 'web_research' => 50, 'manual' => 90];

    public function run(Lead $lead, EnrichmentContext $ctx): void
    {
        foreach (ContactScorer::phones($ctx) as $phone) {
            $this->savePhone($lead, $phone);
        }

        $this->saveOthers($lead, $ctx);
        $this->rescore($lead, $ctx);
    }

    /**
     * Scores every phone of the lead again and picks the primary; also without a new run
     * (leads:rescore-contacts), from what lead_contacts holds.
     */
    public function rescore(Lead $lead, ?EnrichmentContext $ctx = null): void
    {
        $blocked = Conversation::where('empresa_id', $lead->empresa_id)->where('status', 'blocked')
            ->whereNotNull('telefone_e164')->pluck('telefone_e164')->all();
        foreach ($lead->contacts()->whereIn('tipo', ['whatsapp', 'telefone'])->get() as $contact) {
            if (in_array($contact->valor_e164, $blocked, true)) {
                $contact->update(['confianca' => 0, 'dono_confirmado_em' => null, 'provavel_decisor' => false]);
                continue;
            }
            if ($check = $ctx?->whatsapp[$contact->valor_e164] ?? null) {
                $contact->fill(['tem_whatsapp' => $check['tem'], 'business_name' => $check['business_name'], 'verificado_em' => now()]);
            } elseif (isset($ctx?->verified[$contact->valor_e164])) {
                $contact->verificado_em = now();   // line type from Twilio Lookup
            }
            if ($contact->dono_confirmado_em) {
                $contact->tem_whatsapp = true;   // the owner wrote from it
            }
            if ($contact->tem_whatsapp !== null) {
                $contact->tipo = $contact->tem_whatsapp ? 'whatsapp' : 'telefone';
            }

            $contact->confianca = $contact->dono_confirmado_em
                ? 100
                : ContactScorer::score($contact->origens ?: [$contact->origem], $contact->line_type, $contact->tem_whatsapp, $contact->business_name, $lead->porte);
            $contact->isDirty() && $contact->save();
        }

        $this->pickPrimary($lead, $ctx);
    }

    /** @param array{e164: string, valor: string, line_type: string, whatsapp: bool, decisor: bool, origem: string, origens: list<string>, evidencia: ?string, check: ?array} $phone */
    private function savePhone(Lead $lead, array $phone): void
    {
        $rows = $lead->contacts()->where('valor_e164', $phone['e164'])->orderBy('id')->get();

        // One row per number: a number first seen as "telefone" becomes "whatsapp" when evidence shows up.
        $rows->slice(1)->each->delete();
        $contact = $rows->first() ?? new LeadContact(['lead_id' => $lead->id, 'empresa_id' => $lead->empresa_id]);

        // A source seen in an earlier run still counts (the site may just be down today).
        $origens = array_values(array_unique([...($contact->origens ?? []), ...$phone['origens']]));
        $origem = collect($origens)->sortByDesc(fn (string $o) => ContactScorer::base($o))->first();

        $contact->fill([
            'tipo'             => $phone['whatsapp'] || $contact->tipo === 'whatsapp' ? 'whatsapp' : 'telefone',
            'valor'            => $phone['valor'],
            'valor_e164'       => $phone['e164'],
            'line_type'        => $phone['line_type'],
            'origem'           => $origem,
            'origens'          => $origens,
            'provavel_decisor' => ($phone['decisor'] && ($phone['whatsapp'] || $phone['line_type'] === 'mobile')) || $contact->provavel_decisor,
            'evidencia'        => $phone['evidencia'],
            'confianca'        => $contact->confianca ?? 0,
        ])->save();
    }
    private function saveOthers(Lead $lead, EnrichmentContext $ctx): void
    {
        $seen = [];
        foreach ($ctx->signals as $signal) {
            /** @var ContactSignal $signal */
            $key = $signal->tipo . '|' . mb_strtolower($signal->valor);
            if ($signal->tipo === 'phone' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            LeadContact::updateOrCreate(
                ['lead_id' => $lead->id, 'tipo' => $signal->tipo, 'valor' => $signal->valor],
                [
                    'empresa_id' => $lead->empresa_id,
                    'origem'     => $signal->origem,
                    'origens'    => [$signal->origem],
                    'confianca'  => self::OTHER_CONFIDENCE[$signal->origem] ?? 50,
                    'evidencia'  => $signal->evidencia ? mb_substr($signal->evidencia, 0, 255) : null,
                ],
            );
        }
    }

    private function pickPrimary(Lead $lead, ?EnrichmentContext $ctx): void
    {
        $contacts = $lead->contacts()->get();
        $minimo = LeadContact::minWhatsAppConfidence();
        // An approached lead keeps its number, unless its own people pointed to another.
        // A number that denied being theirs, or asked to stop, is not kept.
        $current = $lead->telefone_e164 !== null && LeadQuality::messaged($lead)
            && !Conversation::where('empresa_id', $lead->empresa_id)->where('telefone_e164', $lead->telefone_e164)
                ->where('status', 'blocked')->exists() ? $lead->telefone_e164 : null;

        $primary = $contacts
            ->filter(fn (LeadContact $c) => $c->isPhone() && $c->confianca >= $minimo
                && ContactScorer::reachable($c->tem_whatsapp, $c->tipo === 'whatsapp', $c->line_type)
                && ($current === null || $c->valor_e164 === $current || $c->dono_confirmado_em
                    || in_array($c->valor_e164, $ctx?->referred ?? [], true)))
            // Highest score; on a tie, WhatsApp shown or checked, then the oldest.
            ->sortByDesc(fn (LeadContact $c) => [$c->confianca, $c->tipo === 'whatsapp' ? 1 : 0, -$c->id])
            ->first();
        $primary ??= $current === null ? null : $contacts->first(fn (LeadContact $c) => $c->isPhone() && $c->valor_e164 === $current);

        // What is known says nothing about the number in use: leave the lead as it was.
        if ($current !== null && $primary === null) {
            $this->fillOtherContacts($lead, $contacts);

            return;
        }

        $lead->contacts()->where('is_primary', true)->when($primary, fn ($q) => $q->whereKeyNot($primary->id))->update(['is_primary' => false]);
        $primary?->update(['is_primary' => true]);

        // 0: no number worth a WhatsApp message (call, or the user's own WhatsApp).
        $lead->contact_confidence = $primary?->confianca ?? 0;
        $lead->estrategia = match (true) {
            $primary === null || $primary->confianca < $minimo                => null,
            $primary->confianca >= (int) config('enrichment.direto', 70)     => 'direto',
            default                                                           => 'pedir_indicacao',
        };

        if ($primary && $primary->valor_e164 !== $lead->telefone_e164) {
            $lead->telefone = self::columnPhone($primary);
        } elseif (!$primary && $lead->telefone_e164 && !$contacts->contains('valor_e164', $lead->telefone_e164)) {
            // The phone shown was a contact since removed (an accountant's): back to the best one left.
            $fallback = $contacts->filter(fn (LeadContact $c) => $c->isPhone())->sortByDesc('confianca')->first();
            $lead->telefone = $fallback ? self::columnPhone($fallback) : $lead->telefone;
        }

        $this->fillOtherContacts($lead, $contacts);
    }

    /** leads.telefone is varchar(20), and a site may write the number longer than that. */
    private static function columnPhone(LeadContact $contact): string
    {
        return mb_strlen($contact->valor) <= 20 ? $contact->valor : $contact->valor_e164;
    }

    private function fillOtherContacts(Lead $lead, Collection $contacts): void
    {
        $lead->email = $lead->email ?: $contacts->firstWhere('tipo', 'email')?->valor;
        $lead->instagram = $lead->instagram ?: $contacts->firstWhere('tipo', 'instagram')?->valor;
    }
}
