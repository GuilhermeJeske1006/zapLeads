<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Services\Enrichment\Steps\ContactResolverStep;
use App\Services\Scoring\LeadScoringService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Stops automation for a wrong recipient without opting the prospect out at other numbers. */
class ContactIdentityService
{
    public function __construct(
        private readonly ContactResolverStep $resolver,
        private readonly LeadScoringService $scoring,
    ) {}

    public function rejectWrongRecipient(Message $message): bool
    {
        $conversation = $message->conversation;
        if (!$conversation || $message->sender !== 'lead') {
            return false;
        }

        $leads = Lead::where('empresa_id', $conversation->empresa_id)
            ->where(function ($query) use ($conversation) {
                if ($conversation->telefone_e164) {
                    $query->where('telefone_e164', $conversation->telefone_e164)
                        ->orWhereHas('contacts', fn ($contact) => $contact->where('valor_e164', $conversation->telefone_e164));
                } else {
                    $query->whereRaw('1 = 0');
                }
                $query->when($conversation->lead_id, fn ($q) => $q->orWhere('id', $conversation->lead_id));
            })->get();

        $text = self::normalize((string) $message->message);
        $wrong = preg_match('/\b(?:numero (?:errado|equivocado|incorrecto)|(?:este|esse|este es el) numero (?:agora |ahora )?(?:e |es |pertence a )?(?:de )?outra pessoa|no soy (?:esa|esta) persona|nao sou (?:essa|esta) pessoa)\b/', $text) === 1;
        // A correction of the phrase is not an identity denial.
        if (preg_match('/\b(?:nao (?:e |foi )?(?:um |o )?numero (?:errado|equivocado)|no es (?:un |el )?numero (?:equivocado|incorrecto))\b/', $text)) {
            $wrong = false;
        }
        // "passei o número errado, o certo é ..." corrects a number they gave, not ours.
        if (preg_match('/\b(?:passei|mandei|digitei|escrevi|enviei|dei) (?:o |um )?numero (?:errado|equivocado)\b/', $text)) {
            $wrong = false;
        }
        // "não sou o João, sou a atendente": someone at the same business, who knows the person.
        $colleague = preg_match('/\b(?:(?:sou|aqui e) (?:a |o )?(?:atendente|recepcionista|caixa|gerente|garcom|garconete|funcionari[oa]|soci[oa])|(?:do|da|no|na) (?:caixa|recepcao|balcao|atendimento)|vou (?:passar|chamar|avisar)|(?:ele|ela) (?:nao )?(?:ta|esta|chega|volta|saiu|foi)|trabalho (?:com|para|pro|pra) (?:ele|ela))\b/', $text) === 1
            && !preg_match('/\b(?:nao conheco|nao existe|nunca ouvi|engano|numero errado)\b/', $text);
        foreach ($colleague ? [] : $leads as $lead) {
            $names = array_filter([$lead->decisor_nome, ...$lead->socios()->pluck('nome')->all()]);
            foreach ($names as $name) {
                $first = explode(' ', self::normalize($name))[0];
                if ($first !== '' && preg_match('/\b(?:nao sou|no soy) (?:a |o |el |la )?'.preg_quote($first, '/').'\b/', $text)) {
                    $wrong = true;
                }
            }
        }
        if (!$wrong) {
            return false;
        }

        DB::transaction(function () use ($conversation, $leads) {
            // Block first: queued replies and contact rescoring must see the recipient is invalid.
            $conversation->update(['status' => 'blocked']);
            foreach ($leads as $lead) {
                if (!$conversation->telefone_e164) {
                    continue;
                }
                $primaryRejected = $lead->telefone_e164 === $conversation->telefone_e164;
                $lead->contacts()->where('valor_e164', $conversation->telefone_e164)->update([
                    'dono_confirmado_em' => null, 'provavel_decisor' => false, 'confianca' => 0, 'is_primary' => false,
                ]);
                if ($primaryRejected) {
                    $lead->dono_confirmado_em = null;
                    OutreachDraft::where('lead_id', $lead->id)->whereIn('status', OutreachDraft::PENDING)
                        ->update(['status' => 'skipped', 'erro' => 'wrong_recipient']);
                    SequenceEnrollment::where('lead_id', $lead->id)->where('status', 'active')->update(['status' => 'stopped']);
                }
                $this->resolver->rescore($lead);
                $this->scoring->score($lead);
                $lead->save();
            }
        });

        return true;
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
