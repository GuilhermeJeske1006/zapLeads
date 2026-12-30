<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\HandoffCase;
use Illuminate\Support\Str;

/**
 * The playbook's decision table for a reply: what goes to a person, to whom and why. The clear
 * cases (discount, demo, seller, a customer with a failure) are decided here, before the AI
 * writes; the rest comes from the extra fields the AI answers with.
 *
 * A decision is ['motivo' => ProspectingHandoff::MOTIVOS key, 'preferencia' => ?string, 'resumo' => ?string].
 */
final class PlaybookConversation
{
    public const DEMO_ASKED = 'aguardando_preferencia';
    public const DEMO_WAITING = 'aguardando_vendedor';

    /** Extra fields of the reply schema. Texts are "" when the contact didn't say. */
    public const FIELDS = [
        'dor_confirmada' => ['type' => 'boolean', 'description' => 'true só quando o próprio CONTATO descreveu uma dificuldade na operação.'],
        'dificuldade'    => ['type' => 'string', 'description' => 'A dificuldade dita pelo CONTATO, curta. Vazio se não disse.'],
        'modulo'         => ['type' => 'string', 'description' => 'Módulo ou recurso de que se falou. Vazio se nenhum.'],
        'objecao'        => ['type' => 'string', 'description' => 'Objeção do CONTATO, curta. Vazio se não houve.'],
        'preferencia'    => ['type' => 'string', 'description' => 'Dia e período que o CONTATO prefere para a demonstração, com as palavras dele. Vazio se não disse.'],
        'proximo_passo'  => ['type' => 'string', 'description' => 'O que foi combinado como próximo passo. Vazio se nada.'],
        'destino'        => ['type' => 'string', 'enum' => ['nenhum', 'vendas', 'suporte'], 'description' => 'Para quem a conversa vai agora; "nenhum" enquanto você segue conversando.'],
        'motivo_repasse' => ['type' => 'string', 'enum' => ['nenhum', 'demonstracao', 'vendedor', 'negociacao', 'sem_fonte', 'suporte']],
        'intencao_incerta' => ['type' => 'boolean', 'description' => 'true quando não dá para entender o que o CONTATO quer.'],
        'resposta'       => ['type' => 'string', 'description' => 'Só com destino diferente de "nenhum" ou etapa "humano": UMA frase que responde ou reconhece o que o CONTATO perguntou ou pediu (o que os dados respondem, responda; o que não pode, diga com honestidade que não; o que depende de confirmação, diga qual ponto). Sem citar repasse, contato ou protocolo, sem prazo e sem pergunta. Senão, vazio.'],
    ];

    private const PREFERENCE = '/\b(segunda|terca|quarta|quinta|sexta|sabado|domingo|amanha|hoje|semana que vem|proxima semana|de manha|pela manha|a tarde|de tarde|pela tarde|a noite|qualquer (?:dia|horario|hora))\b|\b\d{1,2}\s*h(?:\d{2})?\b|\b\d{1,2}:\d{2}\b|\bdia \d{1,2}\b|\b\d{1,2}\/\d{1,2}\b|\bas \d{1,2}\b|(?<!boa )(?<!mais )\b(manha|tarde|noite)\b|\bdepois do almoco\b|\bfim d[eao] (?:dia|tarde|semana|expediente)\b|\bmes que vem\b/';

    // A customer of ours saying so, never "a customer of the other system".
    private const CUSTOMER = '/\b(?:ja (?:sou|somos) clientes?|(?:sou|somos) clientes? (?:de (?:voces|vcs)|da veddi|ai)|cliente (?:de (?:voces|vcs)|da veddi)|sou assinante)\b(?! (?:de|do|da|dos|das) (?!voces|vcs|veddi))|\b(?:uso|usamos|assino|assinamos|a gente usa) (?:a veddi|o sistema de (?:voces|vcs))\b/';

    // A discount asked of us, not one the restaurant gives its own customers.
    private const DISCOUNT = '/\bse (?:der|fizer|tiver|rolar|conseguir(?:em)?)\b.{0,20}\b(?:desconto|abatimento)\b'
        . '|\b(?:(?<!sistema )consegue[m]?(?: (?:dar|fazer))?|consigo|teria[m]?|me da|me de|me faz|me consegue|poderiam? (?:dar|fazer)|pode[m]? (?:me )?(?:dar|fazer)|quero|queria|preciso de)(?: (?:um|uma|algum|mais))?(?: bom)? (?:desconto|abatimento)\b(?! (?:por |pro |em |(?:no|na) (?!plano|mensal|valor|preco|assinatura)))'
        . '|^(?:(?:e|mas|ai|entao|oi|ola|ok|voces|vcs|consegue[m]?|pode[m]?)[, ]+)*(?:tem|faz(?:em)?|rola|teria[m]?|da|dar|fazer)(?: (?:um|uma|algum|mais))?(?: bom)? (?:desconto|abatimento)(?: (?:ai|na mensalidade|no plano|no valor|nisso|(?:pra|para) (?:mim|nos|gente|fechar|assinar)(?: hoje)?|se (?:eu )?(?:fechar|assinar)(?: hoje)?))?\s*[?!.]*$'
        . '|\bdesconto\b.{0,25}\b(?:fecho|assino|contrato)\b|\b(?:fecho|assino|fechar|assinar)\b.{0,25}\bdesconto\b'
        . '|\b(?:faz(?:em)? por menos|condicao especial|melhorar? (?:o )?(?:preco|valor)|negociar (?:o )?(?:preco|valor))\b/';

    // Talk about their own discounts or what the system does with them, or an automatic greeting.
    private const NOT_ASKING_US = '/\b(?:cupom|cupons|client\w*|fregue\w*|no pedido|nos pedidos|balcao|comanda|cardapio|progressivo|agradecemos'
        . '|calcula\w*|automatic\w*|retirada|garcom|frete|entregador\w*|motoboy)\b|\bbem.?vind'
        . '|\bnao (?:quero|preciso|precisa|queria)\b[^,.!?]{0,20}\b(?:desconto|abatimento)\b/';

    private const ASKS_TO_TALK = '(?:quero|posso|gostaria de|prefiro|preciso|queria) (?:falar|conversar) (?:com|c) (?:o |um |uma |a )?';

    // Someone else's person ("o atendente do iFood") or handing something to theirs.
    private const NOT_OURS = '(?! (?:do|da) (?!veddi|vendas|voces|vcs|sistema))(?! (?:o|os|a) (?:pedidos?|comandas?|contas?)\b)';

    // Saying no, leaving it for later or asking for it by message is not asking for a demo.
    private const NOT_A_DEMO = '/\b(?:nao|nem|sem)\b[^,.!?]{0,30}\b(?:demonstracao|demo)\b|\bdepois\b(?! d[aoe]s?\b).{0,20}\b(?:marca\w*|vejo|ve|falo|fala\w*|agenda\w*|combina\w*)\b|\b(?:manda|mandar|mande|envia|enviar|envie)\b.{0,30}\b(?:demonstracao|demo)\b|\b(?:demonstracao|demo)\b.{0,20}\bpor (?:aqui|whats\w*|mensagem)\b/';

    // Refusing it, wanting something else first, a recording, someone else's, or an automatic greeting.
    private const NOT_OUR_DEMO = '/\b(?:parar|para com|chega de)\b.{0,30}\b(?:demonstracao|demo)\b|\bantes d[aeo]\b.{0,25}\b(?:demonstracao|demo)\b'
        . '|\b(?:demonstracao|demo)\b\W+(?:nao|nem)\b|\b(?:demonstracao|demo)\b.{0,15}\b(?:gravad\w*|em video|de que|do concorrente)\b'
        . '|\bbem.?vind|\bagradecemos\b|\bclique\b/';

    // Leaving it for later, being busy or telling their own hours is not offering a time.
    private const NO_TIME_OFFERED = '/\b(?:te (?:falo|aviso|retorno|chamo|dou)|(?:eu|a gente) (?:ve|vejo|vemos|fala|falo|retorna)|vou (?:ver|verificar|falar|perguntar|confirmar|pensar)'
        . '|correria|corrido|complicad\w*|ocupad\w*|abrimos|abrem? (?:as|so|de)|atendemos|funcionamos|fechamos as|bem.?vind\w*|agradecemos|horario de (?:atendimento|funcionamento))\b/';

    private const CALLBACK = '/\bme (?:chama|chame|ligue|liga|procura|procure|retorna|retorne)\b/';

    /** What is decided before the AI writes; null: the AI answers. */
    public function rules(Conversation $conversation, string $text): ?array
    {
        $input = Str::lower(Str::ascii(Str::squish($text)));
        if ($input === '') {
            return null;
        }
        $preference = $this->saysWhen($input) ? trim($text) : null;

        if (preg_match(self::CUSTOMER, $input)
            && !preg_match('/\bnao (?:uso|usamos|sou|somos|assino|assinamos)\b/', $input)
            && !preg_match('/\b(?:ser|virar|tornar) cliente\b/', $input)
            && preg_match('/\b(trav\w*|parou|parad[oa]|caiu|nao (?:abre|funciona|imprime|carrega|entra|consigo)|erro|problema|bug|ajuda|suporte|sumiu)\b/',
                preg_replace('/\b(?:sem|nao tem|nenhum) problema(?: nenhum)?\b|\bproblema nenhum\b/', '', $input))) {
            return ['motivo' => 'suporte', 'preferencia' => null, 'resumo' => 'Cliente com problema de uso.'];
        }

        // The day or period Ana asked for. Anything else is for the AI to answer.
        if ($this->awaitingDay($conversation)) {
            if (preg_match('/\b(deixa (?:pra la|quieto)|nao quero|sem interesse|depois eu (?:vejo|falo)|cancela)\b/', $input)) {
                $this->remember($conversation, ['demo' => null, 'proximo_passo' => 'Contato recuou da demonstração.']);

                return null;
            }
            if ($preference !== null) {
                return ['motivo' => 'demonstracao', 'preferencia' => $this->saidSinceLastAnswer($conversation) ?? $preference, 'resumo' => null];
            }
        }

        if (preg_match(self::DISCOUNT, $input) && !preg_match(self::NOT_ASKING_US, $input)) {
            return ['motivo' => 'negociacao', 'preferencia' => null, 'resumo' => 'Pediu desconto ou condição especial.'];
        }

        if ($this->asksForSeller($input)) {
            return ['motivo' => 'vendedor', 'preferencia' => $preference, 'resumo' => 'Pediu para falar com o vendedor.'];
        }

        if (!preg_match('/\bnao (?:quero|preciso|tenho interesse)\b/', $input) && !preg_match(self::NOT_A_DEMO, $input) && !preg_match(self::NOT_OUR_DEMO, $input)
            && (preg_match('/\b(quero|queria|gostaria|podemos|pode|vamos|da pra|marca\w*|agend\w*|fazer|ver)\b.{0,30}\b(demonstracao|demo)\b|\b(demonstracao|demo)\b.{0,30}\b(sim|quero|pode)\b|^(?:uma )?(?:demonstracao|demo)\b/', $input)
                || $this->acceptedDemoInvite($conversation, $input))) {
            return ['motivo' => 'demonstracao', 'preferencia' => $preference, 'resumo' => null];
        }

        return null;
    }

    /** Ana asked for a day or period and the case that asked for it wasn't closed since. */
    public function awaitingDay(Conversation $conversation): bool
    {
        if (($this->state($conversation)['demo'] ?? null) !== self::DEMO_ASKED) {
            return false;
        }
        $status = HandoffCase::where('conversation_id', $conversation->id)->latest('id')->value('status');

        return $status === null || in_array($status, HandoffCase::OPEN, true);
    }

    /** A day or period the contact offers, not one they ask about or rule out. */
    private function saysWhen(string $input): bool
    {
        if (preg_match(self::CALLBACK, $input) || preg_match(self::NO_TIME_OFFERED, $input)
            || (str_contains($input, '?') && preg_match('/\b(funciona\w*|custa|preco|valor|quanto|como|tem|voces|vcs)\b/', $input))) {
            return false;
        }

        // A day ruled out doesn't count; another one in the same message does.
        foreach (preg_split('/[,.;!?]| mas /', $input) as $clause) {
            if (preg_match(self::PREFERENCE, $clause) && !preg_match('/\bnao\b/', $clause)) {
                return true;
            }
        }

        return false;
    }

    /** Day and period may come in separate messages of one burst, which gets a single answer. */
    private function saidSinceLastAnswer(Conversation $conversation): ?string
    {
        $answered = (int) $conversation->messages()->where('sender', '!=', 'lead')->max('id');
        $said = $conversation->messages()->where('sender', 'lead')->where('id', '>', $answered)->orderBy('id')->pluck('message')
            ->map(fn ($text) => trim((string) $text))
            ->filter(fn (string $text) => $this->saysWhen(Str::lower(Str::ascii(Str::squish($text)))))
            ->unique()->implode(', ');

        return $said !== '' ? $said : null;
    }

    /** The seller or a person of ours, not the restaurant's own attendant or partner. */
    private function asksForSeller(string $input): bool
    {
        if (preg_match('/\bnao (?:quero|preciso)\b/', $input)) {
            return false;
        }
        if (preg_match('/\b' . self::ASKS_TO_TALK . '(?:vendedor[a]?|consultor[a]?|atendente|humano)\b' . self::NOT_OURS . '/', $input)
            || preg_match('/(?:\bme |^(?:(?:por favor|pode|entao|sim|ok|oi|ai),? )*)(?:chama|chamar|chame|passa|passar|passe) (?:(?:o|um|uma|a|pro|pra o|para o|para um|com o|com um) )?(?:vendedor[a]?|consultor[a]?|atendente)\b' . self::NOT_OURS . '/', $input)) {
            return true;
        }

        return preg_match('/\b' . self::ASKS_TO_TALK . '(?:pessoa|alguem)\b(?! (?:que|responsavel|(?:da|do) (?:minha|meu|financeiro|cozinha|caixa|salao)))/', $input)
            && !preg_match('/\bantes de (?:decidir|fechar|responder|assinar)\b|\bprimeiro\b/', $input);
    }

    /** A lone emoji or punctuation: nothing to understand, hand over or count. */
    public static function saysNothing(string $text): bool
    {
        return trim($text) !== '' && preg_match('/[\p{L}\p{N}]/u', $text) !== 1;
    }

    /** Keeps what the AI read in the reply and says whether it goes to a person. */
    public function decide(Conversation $conversation, array $reply): ?array
    {
        // An automatic greeting says nothing about what the person wants, and neither does an emoji.
        $last = (string) $conversation->messages()->where('sender', 'lead')->latest('id')->value('message');
        if (($reply['etapa'] ?? null) === 'automatica' || self::saysNothing($last)) {
            return null;
        }
        $state = $this->state($conversation);
        $said = array_filter(array_map(
            fn ($value) => trim((string) $value),
            array_intersect_key($reply, array_flip(['dificuldade', 'modulo', 'objecao', 'preferencia', 'proximo_passo'])),
        ));
        $uncertain = ($reply['intencao_incerta'] ?? false) === true ? (int) ($state['incertas'] ?? 0) + 1 : 0;
        $this->remember($conversation, $said + [
            'dor_confirmada' => ($state['dor_confirmada'] ?? false) || ($reply['dor_confirmada'] ?? false) === true,
            'incertas'       => $uncertain,
        ]);

        $destino = $reply['destino'] ?? 'nenhum';
        $motivo = $reply['motivo_repasse'] ?? 'nenhum';
        $preferencia = $said['preferencia'] ?? null;

        if ($destino === 'suporte') {
            return ['motivo' => 'suporte', 'preferencia' => null, 'resumo' => null];
        }
        if (($reply['etapa'] ?? null) === 'agendada' || ($destino === 'vendas' && $motivo === 'demonstracao')) {
            return ['motivo' => 'demonstracao', 'preferencia' => $preferencia, 'resumo' => null];
        }
        // "vendas" without a reason, on a reply that itself asks for nobody, is not a handover.
        if ($destino === 'vendas' && ($motivo !== 'nenhum' || ($reply['etapa'] ?? 'humano') === 'humano')) {
            return ['motivo' => in_array($motivo, ['negociacao', 'sem_fonte'], true) ? $motivo : 'vendedor', 'preferencia' => $preferencia, 'resumo' => null];
        }

        if ($uncertain < 2) {
            return null;
        }
        // Counted again from zero: after the bot gets the conversation back, one unclear message isn't two.
        $this->remember($conversation, ['incertas' => 0]);

        return ['motivo' => 'sem_fonte', 'preferencia' => null, 'resumo' => 'Triagem: intenção não ficou clara em duas mensagens seguidas.'];
    }

    public function state(Conversation $conversation): array
    {
        return (array) ($conversation->qualificacao ?? []);
    }

    public function remember(Conversation $conversation, array $values): void
    {
        $state = array_filter([...$this->state($conversation), ...$values], fn ($v) => $v !== null && $v !== '');
        $conversation->forceFill(['qualificacao' => $state])->save();
    }

    private function acceptedDemoInvite(Conversation $conversation, string $input): bool
    {
        // Only a short yes, with or without a day: a question or a "but" is for the AI.
        if (!preg_match('/^(?:sim|quero|pode(?: ser)?|claro|bora|vamos|ok|por favor|gostaria|com certeza)\b/', $input)
            || str_contains($input, '?') || str_word_count($input) > 8
            || preg_match('/\b(?:mas|nao|antes|preco|valor|quanto|como|saber|vou ver|vou pensar|vamos ver)\b|\bdepois\b(?! d[aoe]s?\b)|^ok\b.*\bobrigad/', $input)) {
            return false;
        }
        $last = (string) $conversation->messages()->where('sender', '!=', 'lead')->where('status', '!=', 'failed')
            ->latest('id')->value('message');

        return str_contains($last, InviteExperiment::VARIANTS['demonstracao']);
    }
}
