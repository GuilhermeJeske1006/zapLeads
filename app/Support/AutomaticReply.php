<?php

namespace App\Support;

/**
 * The away message or greeting a contact's own WhatsApp sends by itself: nobody answered yet, so
 * it ends no follow-up. Errs towards "a person wrote": a refusal or a price question never matches.
 */
final class AutomaticReply
{
    /** Company-voice phrases a person rarely types to answer a sales message. */
    private const MARKERS = '/\b((mensagem|resposta) autom[aá]tica|mensaje autom[aá]tico'
        . '|agradecemos (o |pelo |por )?(o )?(seu |vosso )?contato'
        . '|(seja |sejam )?bem.?vind[oa]s? (a|à|ao)\b'
        . '|(responderemos|retornaremos|atenderemos) (em breve|assim que|o mais)'
        . '|(em breve|assim que poss[ií]vel)[,]? (responderemos|retornaremos|um de nossos)'
        . '|nosso hor[aá]rio de (atendimento|funcionamento)|hor[aá]rio de (atendimento|funcionamento)\s*:'
        . '|obrigad[oa] (pelo|por) (seu |o )?contato\b.{0,80}\b(como (podemos|posso)|em breve|card[aá]pio|hor[aá]rio)'
        . '|gracias por (su|tu) (mensaje|contacto)\b.{0,80}\b(responderemos|en breve|horario))/iu';

    /** Somebody is answering us. */
    private const HUMAN = '/\b(n[aã]o (tenho|temos|quero|queremos|preciso|precisamos|me interessa)|sem interesse'
        . '|j[aá] (tenho|temos|uso|usamos)|quanto custa|qual (o )?(pre[cç]o|valor))\b/iu';

    /** The greeting asks what the writer wants: worth answering. */
    private const INVITES = '/\?|\b(como (podemos|posso)|em que (podemos|posso)) (te |lhe )?ajudar\b/iu';

    public static function is(string $text): bool
    {
        return preg_match(self::MARKERS, $text) === 1 && preg_match(self::HUMAN, $text) !== 1;
    }

    /** An away notice with nothing to answer: replying would only talk to a machine. */
    public static function isAwayNotice(string $text): bool
    {
        return self::is($text) && preg_match(self::INVITES, $text) !== 1;
    }
}
