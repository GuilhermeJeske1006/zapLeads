<?php

namespace App\Support;

/**
 * The away message, greeting or menu bot a contact's own WhatsApp answers with by itself: nobody
 * answered yet, so it ends no follow-up. Errs towards "a person wrote": a refusal or a price
 * question never matches.
 */
final class AutomaticReply
{
    /** Company-voice phrases a person rarely types to answer a sales message. */
    private const MARKERS = '/\b((mensagem|resposta) autom[aá]tica|mensaje autom[aá]tico'
        . '|agradecemos (o |pelo |por )?(o )?(seu |vosso )?contato'
        . '|(seja |sejam )?bem.?vind[oa]s?(\((a|as)\))? (à|ao|a(?! \w+[aei]r\b))\b|bienvenid[oa]s? (a|al)\b'
        . '|(responderemos|retornaremos|atenderemos) (em breve|assim que|o mais)'
        . '|(em breve|assim que poss[ií]vel)[,]? (responderemos|retornaremos|um de nossos)'
        . '|(em instantes|em breve)\b.{0,40}\b(atendente|consultor|equipe)\b.{0,40}\b(falar|atender|responder|retornar)'
        . '|sua mensagem foi recebida|recebemos (a )?sua mensagem'
        . '|nosso hor[aá]rio de (atendimento|funcionamento)|hor[aá]rio de (atendimento|funcionamento)\s*:'
        . '|nosso atendimento (é|funciona) (das|de)\b'
        // "estamos fechados na segunda, me chama terça" is a person.
        . '|no momento estamos fechad[oa]s|estamos( no momento)? fechad[oa]s no momento|estamos fechad[oa]s[.!,]? (abrimos|voltamos|retornamos)'
        . '|estamos cerrados en este momento|(estamos fora do|fora do nosso) hor[aá]rio|fora do hor[aá]rio de (atendimento|funcionamento)'
        . '|n[aã]o estamos dispon[ií]veis|no estamos disponibles'
        . '|we.?(re| are) (currently )?(unavailable|closed|away)|thanks for (your message|contacting)'
        . '|obrigad[oa] (pelo|por( entrar em)?) (seu |o )?contato\b.{0,160}\b(como (podemos|posso)|em que (podemos|posso)|em breve|em instantes|atendente|card[aá]pio|hor[aá]rio)'
        . '|gracias por (su|tu) (mensaje|contacto)\b.{0,80}\b(responderemos|en breve|horario)|gracias por (comunicarte|comunicarse|contactarnos)'
        . '|fa[cç]a (o )?seu pedido|para (fazer|realizar) (o )?seu pedido.{0,40}(acess|clique|link)|(confira|acesse) (o )?nosso card[aá]pio)/ius';

    /** A menu or virtual assistant: whatever it asks, there is nobody to answer. */
    private const MENU = '/\b(digite|escolha|selecione|elige|elija)\b.{0,40}\b(op[cç]([aã]o|[oõ]es)|opci[oó]n(es)?)\b|op[cç][aã]o inv[aá]lida'
        . '|[1-9]\x{FE0F}?\x{20E3}.*[1-9]\x{FE0F}?\x{20E3}'
        . '|(?<!n[aã]o )(?<!no )\b(sou (o |a )?(assistente|atendente) virtual|soy (el |la )?(asistente|agente) virtual)\b/ius';

    /** Somebody is answering us. */
    private const HUMAN = '/\b(n[aã]o (tenho|temos|quero|queremos|preciso|precisamos|me interessa)|sem interesse'
        . '|j[aá] (tenho|temos|uso|usamos)|quanto custa|qual (o )?(pre[cç]o|valor)'
        . '|(no momento|por enquanto),? n[aã]o(?=\s*([.!,;]|$))|n[aã]o (vamos|vou) (trocar|mudar|querer|contratar|fazer|usar)'
        // "no momento estamos fechados, amanhã te respondo": one person, speaking to us.
        . '|(te|lhe) (respondo|retorno|chamo|falo|ligo)|falo (com )?(voc[eê]|vc|contigo)'
        . '|vou (passar|encaminhar|mostrar|falar) (pr[ao]|para|com|ao)|pode (falar|mandar(?=\s*([.!,]|$))))/iu';

    /** The greeting asks what the writer wants: worth answering. */
    private const INVITES = '/\?|\b(como (podemos|posso)|em que (podemos|posso)) (te |lhe )?ajudar\b/iu';

    public static function is(string $text): bool
    {
        return (preg_match(self::MARKERS, $text) === 1 || preg_match(self::MENU, $text) === 1)
            && preg_match(self::HUMAN, $text) !== 1;
    }

    /** A menu or an away notice with nothing to answer: replying would only talk to a machine. */
    public static function isAwayNotice(string $text): bool
    {
        return self::is($text) && (preg_match(self::MENU, $text) === 1 || preg_match(self::INVITES, $text) !== 1);
    }
}
