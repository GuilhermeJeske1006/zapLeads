<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Names reduced to what identifies them, so Google's name and the Federal Revenue registry compare
 * equal: "Padaria São José Ltda." and "PADARIA SAO JOSE LTDA ME" both become "padaria sao jose".
 * The import and the match run the same rules on each side.
 */
final class NomeNormalizer
{
    /** Legal forms and fillers: they say nothing about which business it is. */
    private const STOP_WORDS = ['ltda', 'limitada', 'me', 'epp', 'eireli', 'sa', 'cia', 'mei'];

    private const STOP_PHRASES = ['comercio de', 'filial'];

    private const STREET_TYPES = [
        'r', 'rua', 'av', 'avenida', 'rod', 'rodovia', 'tv', 'trav', 'travessa', 'al', 'alameda', 'pc', 'pca', 'praca',
        'estr', 'estrada', 'serv', 'servidao', 'lgo', 'largo', 'vl', 'viela', 'bc', 'beco', 'ld', 'ladeira', 'via',
    ];

    private const TITLES = [
        'dr', 'dra', 'doutor', 'doutora', 'prof', 'profa', 'professor', 'professora', 'pe', 'padre', 'cel', 'coronel',
        'gov', 'governador', 'pres', 'presidente', 'sen', 'senador', 'dep', 'deputado', 'maj', 'major', 'cap', 'capitao',
        'ten', 'tenente', 'sgt', 'sargento', 'eng', 'engenheiro', 'des', 'desembargador', 'min', 'ministro', 'ver', 'vereador',
        'gen', 'general', 'mal', 'marechal', 'alm', 'almirante', 'brig', 'brigadeiro', 'sto', 'santo', 'sta', 'santa',
    ];

    /** Words that join a person's names, and how people are addressed. */
    private const NAME_PARTICLES = ['da', 'de', 'do', 'das', 'dos', 'e', 'sr', 'sra', 'srta', 'dona'];

    /** Company names (nome fantasia, razão social, a lead's name). */
    public static function nome(?string $name): string
    {
        $text = self::ascii($name);

        // Before the punctuation goes, or "s/a" and "e cia" would leave stray letters behind.
        $text = preg_replace(['/\bs\s*[\/.]\s*a\b\.?/', '/(&\s*|\be\s+)cia\b\.?/'], ' ', $text);

        // A MEI's name carries the owner's CNPJ or CPF ("12.345.678 MARIA DA SILVA").
        $text = preg_replace_callback('/\d[\d.\/-]*\d/', fn (array $m) => strlen(preg_replace('/\D/', '', $m[0])) >= 8 ? ' ' : $m[0], $text);

        $text = self::words($text);

        foreach (self::STOP_PHRASES as $phrase) {
            $text = preg_replace('/\b' . preg_quote($phrase, '/') . '\b/', ' ', $text);
        }

        $words = array_filter(explode(' ', $text), fn (string $word) => $word !== '' && !in_array($word, self::STOP_WORDS, true));

        return implode(' ', $words);
    }

    /** Cities, neighborhoods and streets: same spelling rules, no words removed. */
    public static function lugar(?string $name): string
    {
        return self::words(self::ascii($name));
    }

    /**
     * Street names without the street type and titles, which Google abbreviates and the registry
     * spells out: "R. Dr. João Bauer" and "RUA DOUTOR JOAO BAUER" both become "joao bauer".
     */
    public static function rua(?string $name): string
    {
        $words = explode(' ', self::lugar($name));
        if (in_array($words[0], self::STREET_TYPES, true) && count($words) > 1) {
            array_shift($words);
        }

        return implode(' ', array_filter($words, fn (string $word) => !in_array($word, self::TITLES, true)));
    }

    /** A person's names only: "Dra. Carla de Souza 💅" → "carla souza". */
    public static function pessoa(?string $name): string
    {
        $words = explode(' ', trim(preg_replace('/[^a-z]+/', ' ', self::ascii($name))));

        return implode(' ', array_filter($words, fn (string $word) => strlen($word) >= 2
            && !in_array($word, self::NAME_PARTICLES, true) && !in_array($word, self::TITLES, true)));
    }

    /**
     * Whether a WhatsApp profile name is this person (a full name from the registry). The profile's
     * first name must be one of the person's names; a profile with more words needs a second match.
     * "Carla" and "Carla Souza" are Carla Souza da Silva; "Carla Mendes" and "Carla Studio Bella" are not.
     */
    public static function mesmaPessoa(?string $perfil, ?string $nome): bool
    {
        $profile = array_values(array_unique(array_filter(explode(' ', self::pessoa($perfil)))));
        $names = array_values(array_filter(explode(' ', self::pessoa($nome))));

        if ($profile === [] || $names === [] || strlen($profile[0]) < 3 || !in_array($profile[0], $names, true)) {
            return false;
        }

        return count($profile) === 1 ? $profile[0] === $names[0] : count(array_intersect($profile, $names)) >= 2;
    }

    private static function ascii(?string $text): string
    {
        return mb_strtolower(Str::ascii(trim((string) $text)));
    }

    /** Only letters and digits, single spaces. */
    private static function words(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', $text)));
    }
}
