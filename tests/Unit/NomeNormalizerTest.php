<?php

namespace Tests\Unit;

use App\Support\NomeNormalizer;
use PHPUnit\Framework\TestCase;

class NomeNormalizerTest extends TestCase
{
    public function test_google_name_and_registry_name_compare_equal(): void
    {
        $this->assertSame('padaria sao jose', NomeNormalizer::nome('Padaria São José Ltda.'));
        $this->assertSame('padaria sao jose', NomeNormalizer::nome('PADARIA SAO JOSE LTDA ME'));
    }

    public function test_removes_legal_forms(): void
    {
        $this->assertSame('construtora alfa', NomeNormalizer::nome('Construtora Alfa S/A'));
        $this->assertSame('construtora alfa', NomeNormalizer::nome('Construtora Alfa S.A.'));
        $this->assertSame('construtora alfa', NomeNormalizer::nome('CONSTRUTORA ALFA SA'));
        $this->assertSame('studio bella', NomeNormalizer::nome('Studio Bella EIRELI'));
        $this->assertSame('wm r empreiteira', NomeNormalizer::nome('WM&R EMPREITEIRA LIMITADA'));
        $this->assertSame('mercado silva', NomeNormalizer::nome('Mercado Silva & Cia.'));
        $this->assertSame('silva', NomeNormalizer::nome('Silva e Cia Ltda EPP'));
    }

    public function test_removes_filler_phrases(): void
    {
        $this->assertSame('bebidas irmaos', NomeNormalizer::nome('Comércio de Bebidas Irmãos Ltda'));
        $this->assertSame('auto pecas brusque', NomeNormalizer::nome('Auto Peças Brusque - Filial'));
    }

    public function test_drops_the_owners_document_from_a_mei_name(): void
    {
        $this->assertSame('maria da silva', NomeNormalizer::nome('12.345.678 MARIA DA SILVA'));
        $this->assertSame('maria da silva', NomeNormalizer::nome('MARIA DA SILVA 12345678901'));
        $this->assertSame('padaria 24 horas', NomeNormalizer::nome('Padaria 24 Horas'));
    }

    public function test_keeps_initials_that_are_not_a_legal_form(): void
    {
        $this->assertSame('otica s andrade', NomeNormalizer::nome('Ótica S. Andrade'));
    }

    public function test_empty_input(): void
    {
        $this->assertSame('', NomeNormalizer::nome(null));
        $this->assertSame('', NomeNormalizer::nome('  Ltda.  '));
        $this->assertSame('', NomeNormalizer::lugar(null));
    }

    public function test_streets_without_type_and_titles(): void
    {
        $this->assertSame('joao bauer', NomeNormalizer::rua('R. Dr. João Bauer'));
        $this->assertSame('joao bauer', NomeNormalizer::rua('RUA DOUTOR JOAO BAUER'));
        $this->assertSame('beira rio', NomeNormalizer::rua('Av. Beira Rio'));
        $this->assertSame('do futuro', NomeNormalizer::rua('R. do Futuro'));
        $this->assertSame('catarina', NomeNormalizer::rua('Rua Sta. Catarina'));
        $this->assertSame('rua', NomeNormalizer::rua('Rua'), 'a lone word is kept');
        $this->assertSame('', NomeNormalizer::rua(null));
    }

    public function test_places_keep_every_word(): void
    {
        $this->assertSame('sao jose dos pinhais', NomeNormalizer::lugar('São José dos Pinhais'));
        $this->assertSame('sao jose dos pinhais', NomeNormalizer::lugar('SAO JOSE DOS PINHAIS'));
        $this->assertSame('rua sete de setembro', NomeNormalizer::lugar('Rua Sete de Setembro,'));
    }
}
