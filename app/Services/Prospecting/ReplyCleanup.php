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

    private const INVENTED_TALK = '/\b(?:falei|conversei)\s+(?:com|c\/)\s+(?:a|o)\s+(?:pizzaria|restaurante|lanchonete|hamburgueria|loja|empresa)\b/iu';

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
