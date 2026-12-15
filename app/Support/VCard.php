<?php

namespace App\Support;

/**
 * A contact card as WhatsApp shares it (vCard 3.0): the name and the phones.
 *
 *   FN:Carla Souza
 *   item1.TEL;waid=5547996918841:+55 47 99691-8841
 */
final class VCard
{
    /**
     * The card as the chat shows it, "Cartão de contato: Carla Souza — (47) 99691-8841"; null when it
     * has neither name nor phone.
     *
     * @param list<string> $telefones
     */
    public static function line(?string $nome, array $telefones, string $region, string $locale): ?string
    {
        $phones = implode(', ', array_map(fn (string $raw) => Phone::display($raw, $region) ?? $raw, $telefones));

        return $nome === null && $phones === ''
            ? null
            : __('messages.inbound_contact_card', ['contato' => implode(' — ', array_filter([$nome, $phones]))], $locale);
    }

    /**
     * @return array{nome: ?string, telefones: list<string>} phones as written; "+<waid>" when the
     *         card carries the WhatsApp id, which always has the country code
     */
    public static function parse(string $vcard): array
    {
        // Long lines are folded: a line starting with a space continues the previous one.
        $lines = preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]/', '', $vcard));

        $nome = null;
        $telefones = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }

            // "item1.TEL;type=CELL;waid=55..." → property TEL with its parameters.
            $params = explode(';', substr($line, 0, $colon));
            $property = strtoupper(preg_replace('/^[^.]*\./', '', array_shift($params)));
            $value = trim(substr($line, $colon + 1));

            if ($property === 'FN' && $value !== '') {
                $nome = mb_substr(str_replace(['\\,', '\\;'], [',', ';'], $value), 0, 255);
            } elseif ($property === 'TEL') {
                $waid = null;
                foreach ($params as $param) {
                    if (preg_match('/^waid=(\d{8,15})$/i', trim($param), $m)) {
                        $waid = '+' . $m[1];
                    }
                }
                if ($waid !== null || $value !== '') {
                    $telefones[] = $waid ?? $value;
                }
            }
        }

        return ['nome' => $nome, 'telefones' => array_values(array_unique($telefones))];
    }
}
