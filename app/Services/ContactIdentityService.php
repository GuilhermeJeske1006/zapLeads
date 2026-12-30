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
    private const BUSINESS = '(?:pizzaria|restaurante|lanchonete|padaria|hamburgueria|acaiteria|marmitaria|confeitaria|sorveteria'
        . '|esfiharia|pastelaria|cafeteria|doceria|mercado|distribuidora|empresa|loja|comercio|estabelecimento|barbearia|salao|bar)';

    /** Said about this chat, not about the operation. */
    private const WRONG = [
        '(?:voce|vc|voces|vcs) (?:estao|esta|tao|ta) (?:com o|no) numero (?:errado|equivocado)',
        '(?:ligou|ligaram|mandou|mandaram|chamou|chamaram) (?:pro|no|para o) numero (?:errado|equivocado)',
        '(?:voce|vc|voces|vcs) (?:ligou|ligaram|mandou|mandaram|chamou) errado',
        'errou (?:de|o) numero', 'o numero (?:ta|esta) errado', 'se equivoco de numero', 'wrong number',
        '(?:este|esse|este es el) numero (?:agora |ahora )?(?:e |es |pertence a )?(?:de )?outra pessoa',
        'no soy (?:esa|esta) persona', 'nao sou (?:essa|esta) pessoa',
        // "aqui não é pizzaria, é hamburgueria" corrects the kind of business, not the number.
        // "..., é delivery de marmita" or "..., sou MEI" corrects too; "é residência" does not.
        '(?:aqui nao e|(?:esse|este) numero nao e (?:de|da|do)) (?:uma? )?' . self::BUSINESS
            . '(?!.*\b(?:e|somos|sou|trabalhamos|fazemos) (?!(?:uma? )?(?:minha )?(?:residencia|casa|particular|numero pessoal|celular pessoal)\b))(?!.*\bpode (?:falar|mandar)\b)',
        'nao conheco (?:essa|esse) ' . self::BUSINESS,
    ];

    /** Past this many words, a bare "número errado" is about something else. */
    private const SHORT = 8;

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
        $wrong = self::deniesTheNumber($text);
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

    private static function deniesTheNumber(string $text): bool
    {
        // "número errado, não sou cliente de vocês": said first, it is about this chat.
        if (preg_match('/^(?:(?:oi|ola|desculpa|e|foi) )*(?:numero (?:errado|equivocado)|(?:voce |vc )?(?:ligou|mandou|chamou) errado)(?=$| nao\b| aqui\b| sou\b)/', $text)) {
            return true;
        }
        // "o motoboy vai no número errado" is a buying question; a correction is not a denial.
        if (preg_match('/\b(?:clientes?|motoboy|entregador|sistema|as vezes|quando)\b|\bnumero errado (?:no|na|do|da) (?:pedido|rua|casa|cadastro|endereco|comanda)\b/', $text)
            || preg_match('/\b(?:nao (?:e |foi )?(?:um |o )?(?:numero (?:errado|equivocado)|engano)|no es (?:un |el )?numero (?:equivocado|incorrecto))\b/', $text)
            // "passei o número errado, o certo é ..." corrects a number they gave, not ours.
            || preg_match('/\b(?:passei|mandei|digitei|escrevi|enviei|dei) (?:o |um )?numero (?:errado|equivocado)\b/', $text)) {
            return false;
        }

        if (preg_match('/\b(?:' . implode('|', self::WRONG) . ')\b/', $text)) {
            return true;
        }
        // "foi um engano e a pizza voltou" is their operation: only a short message says it of this chat.
        if (str_word_count($text, 0, '0123456789') <= self::SHORT
            && preg_match('/\bnumero (?:errado|equivocado|incorrecto)\b|\b(?:e|foi) (?:um )?engano(?! (?:meu|nosso))(?! e\b)/', $text)) {
            return true;
        }

        // "falou com a pessoa errada, quem cuida é o dono" points to someone at the same business.
        return preg_match('/\bpessoa errada\b/', $text) === 1
            && !preg_match('/\b(?:quem (?:cuida|decide|resolve|ve)|(?:o|a) (?:dono|dona|responsavel|gerente))\b/', $text);
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
