<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\ChannelDirectory;
use App\Support\Phone;

/**
 * An empresa's own way of prospecting (today only Veddi's), turned on per empresa with
 * `php artisan prospeccao:playbook`. It changes how a selected lead is talked to and handed over,
 * never which leads are selected. Without it nothing here applies.
 */
final class ProspectingPlaybook
{
    public const VEDDI = 'veddi';

    public const SALES = 'vendas';
    public const SUPPORT = 'suporte';

    /** What each step of the cold cadence asks of the AI, instead of the default tasks. */
    public const FOLLOW_UP_TASKS = [
        'valor' => 'TAREFA: segunda tentativa, sem resposta até aqui. Faça UMA pergunta mais específica que a anterior sobre a rotina, ou ofereça duas opções plausíveis de como funciona hoje. Sem cobrar resposta, sem se apresentar de novo e sem afirmar problema.',
        'novo_angulo' => 'TAREFA: mostre em uma ou duas frases um exemplo útil de um recurso que está em contexto_comercial, sem atribuir problema ao lead nem prometer resultado. Sem se apresentar de novo. Uma pergunta curta é opcional.',
        'encerramento' => 'TAREFA: encerramento cordial em uma ou duas frases: deixe a porta aberta, sem urgência, sem cobrança, sem pergunta e sem se apresentar de novo.',
    ];

    private const SKILL = 'ai/skills/veddi-prospeccao/';

    private function __construct(
        public readonly string $assistant,
        public readonly string $brand,
        private readonly array $phones,
        public readonly bool $lastGoodbye,
    ) {}

    /**
     * Null when the empresa has no playbook, or $channel isn't its prospecting number (the
     * official one never prospects; another commercial one when canal_id names a different one).
     */
    public static function for(?Empresa $empresa, ?WhatsAppChannel $channel = null): ?self
    {
        $config = $empresa?->playbook_prospeccao;
        if (($config['chave'] ?? null) !== self::VEDDI) {
            return null;
        }
        if ($channel && ((int) $channel->empresa_id !== (int) $empresa->id || !$channel->isCommercial()
            || (!empty($config['canal_id']) && (int) $config['canal_id'] !== (int) $channel->id))) {
            return null;
        }
        $region = $empresa->country ?: 'BR';
        $manual = app(ChannelDirectory::class)->manualChannels($empresa);
        $phone = static function (string $role) use ($manual, $config, $region): ?string {
            $number = array_key_exists($role, $manual) ? $manual[$role]?->numero : ($config[$role.'_telefone'] ?? null);

            return filled($number) ? Phone::canonical((string) $number, $region) : null;
        };

        return new self(
            trim((string) ($config['assistente'] ?? '')) ?: 'Ana',
            trim((string) ($config['marca'] ?? '')) ?: 'Veddi',
            [self::SALES => $phone(self::SALES), self::SUPPORT => $phone(self::SUPPORT)],
            (bool) ($config['d10'] ?? true),
        );
    }

    public static function forConversation(?Conversation $conversation): ?self
    {
        return $conversation ? self::for($conversation->empresa, $conversation->whatsappChannel) : null;
    }

    /** "Ana da Veddi": how the first message introduces whoever writes. */
    public function introduction(): string
    {
        return "{$this->assistant} da {$this->brand}";
    }

    /** Rules added to the writing of first messages and follow-ups. */
    public function openingRules(): string
    {
        return str_replace('{apresentacao}', $this->introduction(), trim((string) file_get_contents(resource_path(self::SKILL . 'ABERTURA.md'))));
    }

    /** Rules added to the replies; they prevail over the general conversation skill. */
    public function replyRules(): string
    {
        return trim(preg_replace('/\A---\R.*?\R---\R/s', '', (string) file_get_contents(resource_path(self::SKILL . 'SKILL.md'))));
    }

    /**
     * What a first message (also to a referred contact) must do beyond the general rules: introduce
     * as "Ana da Veddi", say where the number was found when that is known ($origin, ContactOrigin)
     * and never invent it, nor sound like a mailing list asking to answer "sair".
     *
     * @return list<string>
     */
    public function openingViolations(string $message, ?string $origin = null): array
    {
        $lower = mb_strtolower($message);
        $invented = $origin === null && preg_match('/\b(achei|encontrei|peguei|vi)\b[^.?!]{0,40}\b(n[uú]mero|contato|telefone)\b[^.?!]{0,30}\b(site|google|internet|cadastro|cnpj|p[aá]gina)\b/iu', $message);

        return [
            ...(str_contains($lower, mb_strtolower($this->introduction())) ? [] : ['apresentacao']),
            ...($origin !== null && !str_contains($lower, mb_strtolower($origin)) ? ["origem:{$origin}"] : []),
            ...($invented ? ['origem_sem_fonte'] : []),
            ...(preg_match('/\b(achei|encontrei|peguei|consegui|vi)\b[^.?!]{0,60}\b(instagram|insta|facebook)\b/iu', $message) ? ['rede_social'] : []),
            ...(preg_match('/\b(respond\w*|digit\w*|envi\w*|mand\w*)\s+(com\s+)?["\'“]?(sair|parar|pare|baja|stop)\b|\bse n[ãa]o quiser (mais )?receber\b|\bsi no quiere recibir\b/iu', $message) ? ['pede_sair'] : []),
            ...$this->phoneViolations($message),
        ];
    }

    /**
     * A follow-up never introduces again, asks one thing at most and, when it closes, nothing.
     *
     * @return list<string>
     */
    public function followUpViolations(string $message, string $objetivo): array
    {
        $questions = substr_count($message, '?');

        return [
            ...($this->introducesItself($message) ? ['apresentacao_repetida'] : []),
            ...($questions > 1 ? ['multiple_questions'] : []),
            ...($objetivo === 'encerramento' && $questions > 0 ? ['pergunta_no_encerramento'] : []),
            ...($this->setsATime($message) || $this->proposesAnHour($message) ? ['horario'] : []),
            ...$this->phoneViolations($message),
        ];
    }

    /**
     * A reply: one question at most, no second introduction (unless asked who is writing), no time
     * offered or confirmed, which is the seller's to do, and no phone number.
     *
     * @return list<string>
     */
    public function replyViolations(string $message, string $lastInbound, bool $firstContact = false): array
    {
        $violations = [];
        // "Tudo bem?" opening the message is a greeting, not the question of the turn.
        $body = preg_replace('/^\s*(?:(?:oi|olá|bom dia|boa tarde|boa noite)[!,.\s]+)?(?:e aí[,!]?\s+)?tudo (?:bem|certo|bom|joia|j[oó]ia|tranquilo)'
            . '(?:\s+(?:com (?:voc[eê]s?|vcs?)|contigo|por a[ií]|a[ií]))?\s*\?\s*/iu', '', $message);
        // The "?" of a link's query string (the owner bridge) asks nothing.
        if (preg_match('/\?[^?]+\?/u', $this->withoutLinks($body))) {
            $violations[] = 'multiple_questions';
        }
        $askedWho = '/\b(quem|rob[oô]|bot|ia|pessoa|humano|falando|(?:seu|teu) nome|de onde|(?:vc|voc[eê]|vcs|voc[eê]s) fala|conseguiu|que empresa|qual (?:a )?empresa)\b/iu';
        if (!$firstContact && $this->introducesItself($message) && !preg_match($askedWho, $lastInbound)) {
            $violations[] = 'apresentacao_repetida';
        }
        if ($this->setsATime($message)) {
            $violations[] = 'horario';
        }

        return [...$violations, ...$this->phoneViolations($message)];
    }

    /**
     * The first answer to the owner who came through the front desk's link says who is writing: the
     * model tends to jump straight to a question.
     */
    public function welcome(string $message): string
    {
        if ($message === '' || $this->introducesItself($message)) {
            return $message;
        }
        $body = preg_replace('/^\s*(?:oi|olá|ola|bom dia|boa tarde|boa noite)\b[!,.\s]*/iu', '', $message);

        return trim(__('conversation.bridge_welcome', ['quem' => $this->introduction()]) . ' ' . \Illuminate\Support\Str::ucfirst($body));
    }

    /**
     * Drops whole sentences Ana should not say: praise for the system the contact already uses and
     * stock openers. A question is never dropped, nor a message that would end up empty.
     */
    public function polish(string $message): string
    {
        $stock = '/^\W*(?:(?:beleza|certo|entendi|[oó]timo|legal|show)[,!]? )?(?:.{0,60}\b(?:[eé] |parece )?(?:uma |um )?(?:boa|[oó]tima|excelente|[oó]timo|bom) (?:escolha|op[cç][aã]o|sistema|ferramenta|plataforma)\b'
            . '|que (?:bom|[oó]timo|legal) (?:ter voc[eê] por aqui|falar com voc[eê]|saber|que voc[eê])|(?:boa|[oó]tima|excelente) (?:pergunta|escolha))/iu';
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($message));
        $kept = array_filter($sentences, fn (string $s) => str_contains($s, '?') || str_contains($s, $this->brand)
            || preg_match('/R\$|\d/', $s) || preg_match($stock, $s) !== 1);

        return $kept === [] || count($kept) === count($sentences) ? $message : implode(' ', $kept);
    }

    /** "Posso mostrar às 18h?": in a follow-up nobody asked for a time, with or without a day. */
    private function proposesAnHour(string $message): bool
    {
        $contact = '/\b(posso|podemos|que tal|pode ser|fica bom|faz sentido|me chamar|me chama|te chamo|te ligo|mostrar|apresentar|ligar|conversar|falar)\b/iu';
        $hour = '/(?<![\p{L}])(?:às|as|entre|depois das|a partir das|por volta das)\s*\d{1,2}\s*(?:h\b|:\d{2}| horas)/iu';
        foreach (preg_split('/(?<=[.!?])\s+/u', $message) as $sentence) {
            if (preg_match($contact, $sentence) && preg_match($hour, $sentence)) {
                return true;
            }
        }

        return false;
    }

    /** A time offered or confirmed. Talking about the restaurant's own hours is not that. */
    private function setsATime(string $message): bool
    {
        if (preg_match('/\b(agendei|marquei|reservei|confirmei)\b|\bdeixei (?:reservado|marcado|agendado)\b|^\s*(?:agendado|marcado|reservado|confirmado)\s*[!.,:]|\b(demonstra[cç][aã]o|reuni[aã]o)\b[^.!?]{0,40}\b(confirmad[oa]|agendad[oa]|marcad[oa]|reservad[oa])\b|\bhor[aá]rio\s+(?:(?:est[aá]|ficou|foi)\s+)?(confirmado|agendado|marcado|reservado)\b|\b(pode ser|tenho|que tal|fica bom)\b[^.!?]{0,30}\b(às|as)\s*\d{1,2}\s*(h\b|:\d{2})/iu', $message)) {
            return true;
        }
        $day = '/\b(hoje|amanh[ãa]|segunda|ter[cç]a|quarta|quinta|sexta|s[aá]bado|domingo|semana que vem|pr[oó]xima semana)\b/iu';
        $hour = '/\d{1,2}\s*h\b|\d{1,2}:\d{2}|\b(de manh[ãa]|pela manh[ãa]|[àa] tarde|de tarde|[àa] noite)\b/iu';
        $scheduling = '/funciona (?:pra|para) voc[eê]|\b(pode ser|fica bom|serve (?:pra|para)|que tal)\b|\btenho (?:um )?(?:hor[aá]rio|vaga)|\bposso (?:te )?(?:mostrar|ligar|chamar|apresentar)\b|\bvendedor (?:te |vai te )?(?:chama|liga|chamar|ligar)\b|\bte (?:chamo|ligo)\b|\b(combinado|fechado)[,!]|\b(?:est[aá]|fica|ficou|ent[aã]o) (?:marcado|agendado|confirmado|reservado|combinado)\b'
            . '|\b(?:voc[eê] prefere|prefere|consegue) (?:na |no )?(?:hoje|amanh[ãa]|segunda|ter[cç]a|quarta|quinta|sexta|s[aá]bado)\b'
            . '|^\s*(?:ent[aã]o )?(?:ficou|fica) (?:para|pra)\b|\bent[aã]o[.!]$|,\s*confirmad[oa][.!]*$|\bvamos (?:fazer|marcar|agendar|deixar)\b/iu';
        foreach (preg_split('/(?<=[.!?])\s+/u', $message) as $sentence) {
            if (preg_match($day, $sentence) && preg_match($hour, $sentence) && preg_match($scheduling, $sentence)) {
                return true;
            }
        }

        return false;
    }

    /** Who to call is the system's to say: a written number may be anyone's. Links aside. @return list<string> */
    private function phoneViolations(string $message): array
    {
        $text = $this->withoutLinks($message);

        return preg_match('/\d(?:[\s().\-]*\d){7,}/', $text) ? ['telefone'] : [];
    }

    private function withoutLinks(string $message): string
    {
        return preg_replace('~https?://\S+|\bwa\.me/\S+~iu', '', $message);
    }

    private function introducesItself(string $message): bool
    {
        $name = preg_quote($this->assistant, '/');

        return preg_match("/\b(sou|aqui (?:é|e|quem fala é)|me chamo)\b[^.!?]{0,12}\b{$name}\b|\b" . preg_quote($this->introduction(), '/') . '\b/iu', $message) === 1;
    }

    /** E.164 of the people who take over (SALES or SUPPORT); null when not configured. */
    public function phone(string $destination): ?string
    {
        return $this->phones[$destination] ?? null;
    }
}
