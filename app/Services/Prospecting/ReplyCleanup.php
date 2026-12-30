<?php

namespace App\Services\Prospecting;

use Illuminate\Support\Str;

/**
 * Takes out of a reply two things the model writes that a contact must not read: our own sending
 * rules ("só falamos com quem nos procura", "não consigo entrar em contato por esse número") and a
 * conversation with the company that never happened ("falei com a pizzaria").
 */
final class ReplyCleanup
{
    private const EXCUSE = '/(?:\b(?:como|porque|j[aá] que|[eé] que)\s+)?(?:\b(?:a gente|n[oó]s)\s+)?'
        . '(?:\bs[oó]\s+(?:falamos|fala|respondemos|responde|escrevemos|escreve|atendemos|chamamos|chama|posso falar|podemos falar)\s+(?:com\s+|para\s+|pra\s+)?quem\s+(?:nos\s+)?(?:procur|cham|autoriz|escrev)\w*(?:\s+a gente)?'
        . '|\bn[aã]o\s+(?:consigo|posso|podemos|conseguimos)\s+(?:entrar em contato|falar|chamar|mandar mensagem|enviar mensagem|escrever)\s+'
        . '(?:por\s+(?:ele|ela|esse|este|l[aá])|(?:com|para|pra|nesse|neste|no|esse|este)\s+(?:ele|ela|esse|este|n[uú]mero|contato|o dono)|ele|ela|esse n[uú]mero)(?:\s+(?:n[uú]mero|contato))?)/iu';

    private const INVENTED_TALK = '/\b(?:falei|conversei)\s+(?:com|c\/)\s+(?:(?:a|o)\s+(?:pizzaria|restaurante|lanchonete|hamburgueria|loja|empresa|equipe|pessoal)|eles|elas)\b/iu';

    /** The model telling about its own sources: "não consta nos dados que tenho". */
    // Only about its own sources: "o backup dos dados" is the product.
    private const DATA_TALK = '/\b(?:nos|dos) meus dados\b|\bdados que (?:eu )?tenho\b|\bn[aã]o (?:consta|aparece)\b[^.!?]{0,30}\bdados\b|\binforma[cç][aã]o (?:confirmada|dispon[ií]vel)\b[^.!?]{0,20}\b(?:aqui|comigo)\b|\bn[aã]o tenho (?:essa |a )?informa[cç][aã]o confirmada\b|\bn[aã]o (?:vou|posso) inventar\b|\bminhas (?:instru[cç][oõ]es|regras)\b/iu';

    public static function talksOfData(string $message): bool
    {
        return preg_match(self::DATA_TALK, $message) === 1;
    }

    /** Drops those sentences, unless nothing would be left. */
    public static function withoutDataTalk(string $message): string
    {
        if (!self::talksOfData($message)) {
            return $message;
        }
        $kept = array_filter(preg_split('/(?<=[.!?])\s+/u', trim($message), -1, PREG_SPLIT_NO_EMPTY), fn (string $s) => !self::talksOfData($s));

        return $kept === [] ? 'Esse ponto o vendedor confirma.' : implode(' ', $kept);
    }

    public static function clean(string $message, string $locale = 'pt_BR'): string
    {
        if (preg_match(self::EXCUSE, $message) !== 1 && preg_match(self::INVENTED_TALK, $message) !== 1) {
            return $message;
        }

        $kept = [];
        foreach (preg_split('/(?<=[.!?])\s+/u', trim($message), -1, PREG_SPLIT_NO_EMPTY) as $sentence) {
            if (preg_match(self::INVENTED_TALK, $sentence)) {
                continue;
            }
            if (preg_match(self::EXCUSE, $sentence, $found, PREG_OFFSET_CAPTURE)) {
                // What follows the excuse in the same sentence still stands: "..., então <this>".
                $rest = substr($sentence, $found[0][1] + strlen($found[0][0]));
                if (preg_match('/(?:[,;:]|\s(?=(?:ent[aã]o|mas)\b))\s*(?:(?:ent[aã]o|mas|por isso)\b[,\s]*)?(\S.{7,})$/iu', $rest, $after) !== 1) {
                    continue;
                }
                $sentence = Str::ucfirst($after[1]);
            }
            $kept[] = $sentence;
        }

        return $kept === [] ? __('conversation.referral_thanks', [], $locale) : implode(' ', $kept);
    }
}
