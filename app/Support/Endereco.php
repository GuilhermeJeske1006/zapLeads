<?php

namespace App\Support;

/**
 * A Brazilian address split into parts, read from Google's formattedAddress
 * ("R. Moritz Germano Hoffmann, 190 - Centro 1, Brusque - SC, 88350-180, Brasil") or from a
 * "City - State" label. Parts that can't be found are null.
 */
final class Endereco
{
    private const ESTADOS = [
        'acre' => 'AC', 'alagoas' => 'AL', 'amapa' => 'AP', 'amazonas' => 'AM', 'bahia' => 'BA', 'ceara' => 'CE',
        'distrito federal' => 'DF', 'espirito santo' => 'ES', 'goias' => 'GO', 'maranhao' => 'MA', 'mato grosso' => 'MT',
        'mato grosso do sul' => 'MS', 'minas gerais' => 'MG', 'para' => 'PA', 'paraiba' => 'PB', 'parana' => 'PR',
        'pernambuco' => 'PE', 'piaui' => 'PI', 'rio de janeiro' => 'RJ', 'rio grande do norte' => 'RN',
        'rio grande do sul' => 'RS', 'rondonia' => 'RO', 'roraima' => 'RR', 'santa catarina' => 'SC',
        'sao paulo' => 'SP', 'sergipe' => 'SE', 'tocantins' => 'TO',
    ];

    public function __construct(
        public readonly ?string $logradouro = null,
        public readonly ?string $numero = null,
        public readonly ?string $bairro = null,
        public readonly ?string $municipio = null,
        public readonly ?string $uf = null,
        public readonly ?string $cep = null,
    ) {}

    public static function parse(?string $text): self
    {
        $text = trim(preg_replace('/,\s*(Brasil|Brazil)\s*$/iu', '', trim((string) $text)));

        $cep = null;
        if (preg_match('/(?:^|,)\s*(\d{5})-?(\d{3})\s*$/', $text, $m)) {
            $cep = $m[1] . $m[2];
            $text = rtrim(substr($text, 0, -strlen($m[0])));
        }

        [$municipio, $uf] = [null, null];
        if (preg_match('/(?:^|,)\s*([^,]+?)\s+-\s+([^,-]+?)\s*$/u', $text, $m) && ($state = self::uf($m[2])) !== null) {
            [$municipio, $uf] = [trim($m[1]), $state];
            $text = substr($text, 0, -strlen($m[0]));
        }

        [$logradouro, $numero, $bairro] = self::street(trim($text, " ,-"));

        return new self($logradouro, $numero, $bairro, $municipio, $uf, $cep);
    }

    /** The parts of $endereco, with the city from $cidade ("Brusque" or "Guabiruba - Santa Catarina") when it has none. */
    public static function forLead(?string $endereco, ?string $cidade): self
    {
        $address = self::parse($endereco);
        if ($address->municipio !== null) {
            return $address;
        }

        $city = self::parse($cidade);
        if ($city->municipio === null && trim((string) $cidade) !== '' && !str_contains((string) $cidade, ',')) {
            $city = new self(municipio: trim((string) $cidade));
        }

        return new self($address->logradouro, $address->numero, $address->bairro, $city->municipio, $city->uf, $address->cep);
    }

    /** "SC", "sc" or "Santa Catarina" → "SC"; anything else → null. */
    public static function uf(string $state): ?string
    {
        $state = trim($state);
        if (preg_match('/^[A-Za-z]{2}$/', $state)) {
            $state = strtoupper($state);

            return in_array($state, self::ESTADOS, true) ? $state : null;
        }

        return self::ESTADOS[NomeNormalizer::lugar(preg_replace('/^(estado d[eoa]|state of)\s+/i', '', $state))] ?? null;
    }

    /**
     * "R. João Bauer, 127 - 4 - Centro 1" → [R. João Bauer, 127, Centro 1].
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private static function street(string $text): array
    {
        if ($text === '') {
            return [null, null, null];
        }

        // The first ", <number>" ends the street name ("Tv. Guilherme Krieger, Jr, 08 sala 102A").
        if (preg_match('/^(.*?),\s*(\d+[a-z]?|s\/?n)\b(.*)$/iu', $text, $m)) {
            $street = trim(self::lastPart($m[1]));
            $numero = preg_match('/^\d/', $m[2]) ? (ltrim($m[2], '0') ?: '0') : null;
            $bairro = str_contains($m[3], ' - ') ? trim(self::lastPart($m[3])) : null;

            return [$street ?: null, $numero, $bairro ?: null];
        }

        $parts = array_map('trim', explode(' - ', $text));

        return count($parts) > 1 ? [$parts[0], null, end($parts)] : [$text, null, null];
    }

    /** "Rua São Vendelino - R. São Vendelino" → "R. São Vendelino" */
    private static function lastPart(string $text): string
    {
        $parts = explode(' - ', $text);

        return end($parts);
    }
}
