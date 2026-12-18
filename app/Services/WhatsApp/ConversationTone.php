<?php

namespace App\Services\WhatsApp;

final class ConversationTone
{
    public const GUIDANCE = <<<'TEXT'
Escreva como numa conversa de WhatsApp. Use frases curtas, vocabulário do contato e o assunto que ele trouxe. Responda direto, sem elogiar a pergunta, repetir o relato ou começar sempre com "Entendi" ou "Perfeito".
Na abertura, identifique a empresa uma vez e faça uma pergunta concreta sobre a rotina. Não suponha dificuldades. Se o nome for apenas “Atendimento” seguido da marca, diga “Aqui é da” e o nome da empresa. Quando alguém chegar pelo link de indicação, vá direto ao assunto, sem frases de recepção como “Que bom que chegou até aqui”.
Quando a resposta estiver completa, pare. Não acrescente ofertas genéricas de ajuda, convites para avisar se algo der errado, pedidos de permissão para continuar ou promessas de parar de escrever. Respeite recusas. Só confirme a interrupção quando a pessoa pedir.
Pergunte apenas quando a resposta mudar o próximo passo. Nada de transformar cada dúvida em convite para reunião. Não invente experiências pessoais. Se perguntarem sobre automação, responda com clareza.
TEXT;

    /** Remove standalone stock closings from generated text only. Keep the actual answer. */
    public static function finish(string $message): string
    {
        $text = trim($message);
        $pattern = <<<'REGEX'
~
(?:[.!?]\K\s+|\R+)
(?:
    se\s+(?:isso\s+)?não\s+fizer\s+sentido(?:\s+(?:pra|para)\s+voc[eê])?,?\s+
    (?:é\s+só\s+)?me\s+avis(?:a|e|ar)(?:\s+(?:por\s+)?aqui)?
    (?:,?\s+que\s+(?:eu\s+)?não\s+(?:te\s+)?(?:mando|envio|escrevo|chamo)(?:\s+mais)?(?:\s+mensagens?)?)?
  | se\s+algo\s+nesse\s+pedido\s+não\s+saiu\s+como\s+esperado,?\s+me\s+conta\s+(?:por\s+)?aqui
  | (?:qualquer\s+(?:coisa|dúvida)|se\s+precisar\s+de\s+algo),?\s+(?:é\s+só\s+)?(?:me\s+(?:avisar?|avise|chamar?|chame)|fico\s+à\s+disposição)(?:\s+(?:por\s+)?aqui)?
  | (?:fico|estou)\s+à\s+disposição
)
[.!]*\z
~iux
REGEX;
        $answer = rtrim(preg_replace($pattern, '', $text) ?? $text);

        return $answer === '' ? $text : $answer;
    }
}
