<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Whether an inbound message asks to stop receiving messages. Terms match whole words only, so
 * "pare" doesn't match "parece" nor "parar" match "preparar". A bare command ("Sair", "pode parar")
 * is enough; with any word that isn't a filler the term may mean something else ("vou sair", "não quero perder
 * essa promoção"), so the fast model decides. When it can't, a clear term is honoured: messaging
 * someone who asked to stop is the worse mistake. Wording that only may be a request (MAYBE) is
 * honoured on the model's word alone, or "não me liga agora, me liga amanhã" would block.
 */
class OptOutDetector
{
    /** No more offers: prospecting and campaigns end; a meeting already booked stays. */
    public const STOP_MARKETING = 'stop_marketing';

    /** No more messages at all. */
    public const STOP_ALL = 'stop_all';

    /** Refusals of the offer, not of every message. */
    private const MARKETING_TERMS = [
        'nao quero', 'nao tenho interesse', 'no me interesa', 'no quiero',
    ];

    private const STOP_TERMS = [
        'sair', 'parar', 'pare', 'parem', 'stop', 'cancelar', 'remover', 'remova', 'remove', 'removam',
        'descadastrar', 'descadastre', 'descadastra', 'nao me mande',
        'nao me mandem', 'nao mande mais', 'nao mandem mais', 'nao envie mais', 'nao enviem mais',
        // Typed in a hurry: "para de manda msg", "n manda mais mensagem", "não me envia", "chega de msg".
        '(?:para|pare|parem) (?:de (?:me )?(?:manda[a-z]*|envia[a-z]*|mensagem|msgs?)|com (?:isso|essas? (?:mensagem|mensagens|msgs?)))',
        'chega de (?:mensagem|mensagens|msgs?)',
        '(?:nao|n) me (?:manda|mande|mandem|envia|envie|enviem)',
        '(?:nao|n) (?:manda|mande|mandem|mandar|envia|envie|enviem|enviar) (?:mais (?:nada|mensagem|mensagens|msgs?)|(?:mensagem|mensagens|msgs?))',
        'n (?:manda|mande|envia|envie) mais',
        'para de me', 'tira da lista', 'me tira dessa lista', 'me tire da lista',
        'nao manda mais', 'nao mandar mais', 'nao me manda mais', 'nao envia mais', 'nao me chama mais', 'nao me chame mais',
        'me exclui', 'me exclua',
        '(?:apaga|apague|exclui|exclua|deleta|delete|tira|tire|retira|retire|esquece|esqueca) (?:o )?meu (?:numero|contato)',
        '(?:me tira|me tire) (?:dai|daqui)',
        'nao entre mais em contato', 'nao entre em contato novamente', 'me (?:deixa|deixe) em paz',
        'nao me (?:procure|procurem|ligue|liguem|incomode|incomodem) mais', 'nunca mais (?:me )?(?:mande|mandem|envie|enviem)',
        'unsubscribe',
        // Spanish ("es" is a supported locale)
        'deja de', 'dejen de', 'dar de baja', 'darme de baja', 'baja',
        'no me escriban', 'no me escribas', 'no me envien', 'no envien mas', 'no me manden', 'no me contacten',
        'no escriban mas', 'no me llamen', 'paren', 'quitame de la lista', '(?:borra|elimina) mi numero',
    ];

    private const TERMS = [...self::STOP_TERMS, ...self::MARKETING_TERMS];

    /** May be a request to stop: only the model can tell. */
    private const MAYBE = [
        '(?:tira|tire|tirem|tirar|retira|retire|retirar|esquece|esqueca|saca|quita|' . self::ERASE . ')(?: [a-z]+){0,2} '
            . '(?:contato|contacto|numero|lista|cadastro|telefone|dados|datos|dai|daqui)',
        'removid[oa]', '(?:quitame|borrame|eliminame)',
        '(?:nao|n|nunca|no)(?: mais)?(?: me| nos)?(?: mais)? (?:entre[mn]? (?:mais )?em contato|procure[mn]?|ligue[mn]?|chama|chame[mn]?|contacte[ns]?|escriban|llamen)',
        '(?:nunca mais|(?:nao|n|no) (?:me|nos)) (?:mande|mandem|manden|envie|enviem|envien)',
        'em paz', '(?:que|o) saco', 'spam', 'propaganda', 'procon', 'nao autorizo', 'quem autorizou',
        '(?:denunci|bloque|perturb|incomod|molest)[a-z]+',
    ];

    /** The whole message is the order. */
    private const BARE = '/^(?:por favor )?(?:nao envie|nao enviem|nao perturbe|nao me liguem|vou (?:te )?denunciar)(?: (?:por favor|pf|pfv|pfvr))?$/';

    /**
     * "Para!" is an order, but "para aí" is also "wait" and "chega" also "yes, it arrives": the model
     * decides, unless it is shouted.
     */
    private const BARE_UNSURE = '/^(?:por favor )?(?:para|para ai|chega)(?: (?:por favor|pf|pfv|pfvr))?$/';

    /** A complaint in the making: nothing to weigh. */
    private const COMPLAINTS = [
        'denunciar (?:no procon|voces|vcs|como spam|(?:esse|este) numero)',
        'quem (?:te )?autorizou (?:voces |vcs |voce |vc )?(?:a )?(?:me )?(?:mandar|mandarem|enviar|enviarem|chamar)',
    ];

    private const ERASE = '(?:apaga|apague|apaguem|apagar|exclui|exclua|excluam|excluir|deleta|delete|deletem|deletar'
        . '|remove|remova|removam|remover|elimina|elimine|eliminen|eliminar|borra|borre|borren|borrar)';

    private const MY_DATA = 'dados|informacoes|cadastro|datos';

    private const MY_CONTACT = 'contatos?|numeros?|telefones?|contacto';

    /** Up to this many words, a message with a term may be the command itself. */
    private const COMMAND_WORDS = 2;

    /** Words that keep a command a command ("pode parar", "sair por favor"). Any other one may change what it means. */
    private const FILLERS = [
        'por', 'favor', 'pf', 'pfv', 'pfvr', 'plz', 'please', 'porfa', 'pode', 'podem', 'quero', 'me', 'agora', 'tudo',
        'obrigado', 'obrigada', 'obg', 'valeu', 'gracias',
    ];

    public function __construct(
        private readonly AIService $ai,
    ) {}

    public function isOptOut(string $text): bool
    {
        return $this->kind($text) !== null;
    }

    /** STOP_ALL, STOP_MARKETING, or null when $text doesn't ask to stop. */
    public function kind(string $text, bool $classify = true): ?string
    {
        $normalized = self::normalize($text);

        if (preg_match(self::BARE, $normalized) || self::has($normalized, self::COMPLAINTS) || self::erases($normalized, self::MY_DATA)) {
            return self::STOP_ALL;
        }

        if (preg_match(self::BARE_UNSURE, $normalized)) {
            if (str_contains($text, '!') && !str_contains($normalized, 'para ai')) {
                return self::STOP_ALL;
            }

            return $classify && ($this->ai->classificarRespostaProspeccao($text) ?? 'opt_out') === 'opt_out' ? self::STOP_ALL : null;
        }

        $clear = self::has($normalized, self::TERMS);
        if (!$clear && !self::has($normalized, self::MAYBE)) {
            return null;
        }

        $kind = !self::has($normalized, self::STOP_TERMS) && self::has($normalized, self::MARKETING_TERMS)
            ? self::STOP_MARKETING
            : self::STOP_ALL;

        if (self::isCommand($normalized)) {
            return $kind;
        }

        if (!$classify) {
            return null;
        }

        $intent = $this->ai->classificarRespostaProspeccao($text) ?? ($clear ? 'opt_out' : null);

        return $intent === 'opt_out' ? $kind : null;
    }

    /** "Apaga meus dados/meu contato": a request about personal data, which a person has to see. */
    public static function asksErasure(string $text): bool
    {
        return self::erases(self::normalize($text), self::MY_DATA . '|' . self::MY_CONTACT);
    }

    /** Asked for, not asked about: "como apago meus dados?" and "o sistema apaga..." are questions. */
    private static function erases(string $normalized, string $what): bool
    {
        $pattern = '/\b' . self::ERASE . ' (?:todos )?(?:os |as |o |a )?(?:meus?|minhas?|noss[oa]s?|mis?) (?:' . $what . ')\b/';

        if (preg_match($pattern, $normalized, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $before = rtrim(substr($normalized, 0, $match[0][1]));
        $after = substr($normalized, $match[0][1] + strlen($match[0][0]));

        return !preg_match('/\b(?:como|se|quando|sistema|consigo|posso|da pra|da para)\b|\b(?:tenho (?:que|de)|preciso|vou|ia)$/', $before)
            // "do iFood", "do sistema antigo": data somewhere else, not the data we hold.
            && !preg_match('/^ (?:do|no|da|na|de|del|en|em) (?!(?:voces|vcs|sua|seu|ai)\b|(?:sistema|lista|base|cadastro|banco) (?:de )?(?:voces|vcs)\b)/', $after);
    }

    /** Short, and nothing but terms and fillers: there is no sentence to interpret. */
    private static function isCommand(string $normalized): bool
    {
        if (str_word_count($normalized, 0, '0123456789') > self::COMMAND_WORDS) {
            return false;
        }

        $terms = self::TERMS;
        usort($terms, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $rest = preg_split('/ +/', (string) preg_replace('/\b(' . implode('|', $terms) . ')\b/', ' ', $normalized), -1, PREG_SPLIT_NO_EMPTY);

        return array_diff($rest, self::FILLERS) === [];
    }

    /** @param list<string> $terms */
    private static function has(string $normalized, array $terms): bool
    {
        return (bool) preg_match('/\b(' . implode('|', $terms) . ')\b/', $normalized);
    }

    /** Lowercase, no accents or punctuation, single spaces. */
    private static function normalize(string $text): string
    {
        $text = (string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text)));

        return trim($text);
    }
}
