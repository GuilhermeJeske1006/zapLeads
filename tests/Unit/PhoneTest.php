<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    #[DataProvider('numbers')]
    public function test_normalizes_to_e164(string $raw, string $region, ?string $expected): void
    {
        $this->assertSame($expected, Phone::normalize($raw, $region));
    }

    public static function numbers(): array
    {
        return [
            'BR landline without country code'     => ['4733221100', 'BR', '+554733221100'],
            'BR mobile without country code'       => ['47991234567', 'BR', '+5547991234567'],
            'DDD 54 is not Argentina'              => ['54991234567', 'BR', '+5554991234567'],
            'DDD 55 is not the country code'       => ['55991234567', 'BR', '+5555991234567'],
            'Google formatted mobile'              => ['+55 47 99691-8841', 'BR', '+5547996918841'],
            'Google formatted landline'            => ['+55 47 3044-1996', 'BR', '+554730441996'],
            'national format with trunk prefix'    => ['(047) 3322-1100', 'BR', '+554733221100'],
            'digits with country code, no plus'    => ['5547992801006', 'BR', '+5547992801006'],
            'WhatsApp id without ninth digit'      => ['whatsapp:+554792801006', 'BR', '+5547992801006'],
            'old digits without ninth digit'       => ['554792801006', 'BR', '+5547992801006'],
            'valid 8-digit mobile keeps its form'  => ['+55 11 7012-3456', 'BR', '+551170123456'],
            'Argentina mobile preserved'           => ['+5491123456789', 'BR', '+5491123456789'],
            'Argentina national for AR empresa'    => ['011 2345-6789', 'AR', '+541123456789'],
            'US number with plus'                  => ['+14155238886', 'BR', '+14155238886'],
            'US number saved without plus'         => ['14155238886', 'BR', '+14155238886'],
            'too short'                            => ['123', 'BR', null],
            'no digits'                            => ['—', 'BR', null],
        ];
    }

    public function test_canonical_keeps_unvalidated_international_number(): void
    {
        $this->assertSame('+999123', Phone::canonical('whatsapp:+999123'));
        $this->assertNull(Phone::canonical('999123'));
        $this->assertSame('+5547992801006', Phone::canonical('554792801006'));
    }

    public function test_line_type(): void
    {
        $this->assertSame('mobile', Phone::lineType('+5547991234567'));
        $this->assertSame('fixed', Phone::lineType('+554733221100'));
        $this->assertSame('fixed_or_mobile', Phone::lineType('+14155238886'));
        $this->assertSame('unknown', Phone::lineType('+55123'));

        $this->assertTrue(Phone::isLikelyWhatsApp('+5547991234567'));
        $this->assertFalse(Phone::isLikelyWhatsApp('+554733221100'));
    }

    public function test_wa_me_link(): void
    {
        $this->assertSame('https://wa.me/5547996918841', Phone::waMeLink('+55 47 99691-8841'));
        $this->assertSame('https://wa.me/554733221100', Phone::waMeLink('4733221100'));
        $this->assertNull(Phone::waMeLink(''));
        $this->assertSame(
            'https://wa.me/5547996918841?text=Oi%2C%20tudo%20bem%3F%0AVoc%C3%AAs%20atendem%20s%C3%A1bado%3F',
            Phone::waMeLink('(47) 99691-8841', 'BR', "Oi, tudo bem?\nVocês atendem sábado?"),
        );
    }

    public function test_finds_the_numbers_written_in_a_message(): void
    {
        $this->assertSame(['+5547996918841', '+554733334444'], Phone::findIn('fala com a Carla, 47 99691-8841 ou (47) 3333-4444'));
        $this->assertSame(['+5547996918841', '+5547988887777'], Phone::findIn("Carla: +55 47 99691-8841\nJoão: 5547988887777"));
        $this->assertSame(['+14155238886'], Phone::findIn('+1 415 523 8886'), 'with "+", any country');
    }

    public function test_a_number_without_area_code_takes_the_one_of_who_wrote_it(): void
    {
        $this->assertSame(['+5547996918841'], Phone::findIn('o cel dela é 99691-8841', 'BR', '+554733334444'));
        $this->assertSame(['+554732221111'], Phone::findIn('fixo 3222-1111', 'BR', '+554733334444'));
        $this->assertSame([], Phone::findIn('o cel dela é 99691-8841'), 'nobody to take it from');
    }

    public function test_a_number_missing_a_digit_is_not_completed_into_a_strangers(): void
    {
        foreach (['47 99691-884', '4799691-884', '47 99691 884', '(47) 99691-884'] as $typo) {
            $this->assertSame([], Phone::findIn("é {$typo}", 'BR', '+554733334444'), $typo);
        }
        // The old 8-digit form still gets its ninth digit.
        foreach (['47 9691-8841', '(47) 9691 8841', '+55 47 9691-8841', '554796918841', '47 96918841'] as $old) {
            $this->assertSame(['+5547996918841'], Phone::findIn("é {$old}", 'BR', '+554733334444'), $old);
        }
    }

    public function test_a_run_of_digits_without_area_code_is_a_phone_only_when_written_as_one(): void
    {
        foreach (['pedido 20261230', 'protocolo 33221100', 'cep 30130000', 'pix 45999888', 'dia 2026-12-30'] as $text) {
            $this->assertSame([], Phone::findIn($text, 'BR', '+554733334444'), $text);
        }
        foreach (['32221111', 'o fixo é 32221111', 'liga no 3222 1111'] as $text) {
            $this->assertSame(['+554732221111'], Phone::findIn($text, 'BR', '+554733334444'), $text);
        }
        $this->assertSame(['+5547996918841'], Phone::findIn('é o 996918841', 'BR', '+554733334444'));
    }

    public function test_documents_dates_and_prices_are_not_phones(): void
    {
        $text = 'CPF 123.456.789-09, CNPJ 12.345.678/0001-90, CEP 89010-000 ou 89010000, R$ 1.500,00, dia 03/10/2026, pedido 4521';

        $this->assertSame([], Phone::findIn($text, 'BR', '+554733334444'));
    }
}
