<?php

namespace Tests\Unit;

use App\Support\Endereco;
use PHPUnit\Framework\TestCase;

class EnderecoTest extends TestCase
{
    public function test_google_formatted_address(): void
    {
        $a = Endereco::parse('R. Moritz Germano Hoffmann, 190 - Centro 1, Brusque - SC, 88350-180, Brasil');

        $this->assertSame(
            ['R. Moritz Germano Hoffmann', '190', 'Centro 1', 'Brusque', 'SC', '88350180'],
            [$a->logradouro, $a->numero, $a->bairro, $a->municipio, $a->uf, $a->cep],
        );
    }

    public function test_complement_between_number_and_neighborhood(): void
    {
        $a = Endereco::parse('R. João Bauer, 127 - 4 - Centro 1, Brusque - SC, 88350-101, Brasil');
        $this->assertSame(['R. João Bauer', '127', 'Centro 1'], [$a->logradouro, $a->numero, $a->bairro]);

        $b = Endereco::parse('Tv. Guilherme Krieger, Jr, 08 sala 102A - Centro 1, Brusque - SC, 88350-010, Brasil');
        $this->assertSame(['Tv. Guilherme Krieger, Jr', '8', 'Centro 1'], [$b->logradouro, $b->numero, $b->bairro]);
    }

    public function test_street_written_twice_and_no_neighborhood(): void
    {
        $a = Endereco::parse('Rua São Vendelino - R. São Vendelino, 170, Guabiruba - SC, 88360-000, Brasil');

        $this->assertSame(['R. São Vendelino', '170', null, 'Guabiruba', 'SC', '88360000'], [$a->logradouro, $a->numero, $a->bairro, $a->municipio, $a->uf, $a->cep]);
    }

    public function test_without_number_or_street(): void
    {
        $a = Endereco::parse('Av. Beira Rio, s/n - Centro, Blumenau - SC, 89010-000, Brasil');
        $this->assertSame(['Av. Beira Rio', null, 'Centro'], [$a->logradouro, $a->numero, $a->bairro]);

        $b = Endereco::parse('R. Sem Número - Jardim, Recife - PE, 50050-290, Brasil');
        $this->assertSame(['R. Sem Número', null, 'Jardim', 'Recife', 'PE'], [$b->logradouro, $b->numero, $b->bairro, $b->municipio, $b->uf]);

        $c = Endereco::parse('Brusque - SC, 88350-000, Brasil');
        $this->assertSame([null, 'Brusque', 'SC', '88350000'], [$c->logradouro, $c->municipio, $c->uf, $c->cep]);
    }

    public function test_free_text_without_city_keeps_what_it_can(): void
    {
        $a = Endereco::parse('Rua das Flores, 45');

        $this->assertSame(['Rua das Flores', '45', null, null], [$a->logradouro, $a->numero, $a->municipio, $a->uf]);
        $this->assertNull(Endereco::parse(null)->municipio);
    }

    public function test_the_lead_city_fills_in_when_the_address_has_none(): void
    {
        $google = Endereco::forLead('R. do Futuro, 971 - Jaqueira, Recife - PE, 50050-290, Brasil', 'Guabiruba');
        $this->assertSame(['Recife', 'PE'], [$google->municipio, $google->uf], 'the address wins over the search city');

        $label = Endereco::forLead('Rua das Flores, 45', 'Guabiruba - Santa Catarina');
        $this->assertSame(['Rua das Flores', 'Guabiruba', 'SC'], [$label->logradouro, $label->municipio, $label->uf]);

        $typed = Endereco::forLead(null, 'Brusque');
        $this->assertSame(['Brusque', null], [$typed->municipio, $typed->uf]);
    }

    public function test_state_names_and_codes(): void
    {
        $this->assertSame('SC', Endereco::uf('sc'));
        $this->assertSame('SP', Endereco::uf('São Paulo'));
        $this->assertSame('RS', Endereco::uf('State of Rio Grande do Sul'));
        $this->assertNull(Endereco::uf('Centro'));
        $this->assertNull(Endereco::uf('XX'));
    }
}
