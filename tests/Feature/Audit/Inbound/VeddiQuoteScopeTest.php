<?php

namespace Tests\Feature\Audit\Inbound;

use App\Services\Prospecting\VeddiQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** A module wanted in one branch only must never be charged in all of them. */
class VeddiQuoteScopeTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    #[DataProvider('partial')]
    public function test_partial_scope_is_not_quoted_as_all(string $input): void
    {
        $terms = 'Plano VEDDI: R$99/mês com 1 filial; R$79/mês por filial adicional. Ativação única de R$99 após teste. Adicionais por filial/mês: PDV R$99; Fiscal R$149;';
        $empresa = $this->empresa(['contexto_comercial' => ['condicoes_comerciais' => $terms]]);
        $normalized = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii($input));

        $this->assertNull(app(VeddiQuote::class)->estimate($empresa, $normalized));
    }

    public static function partial(): array
    {
        return [
            'só na matriz' => ['tenho 3 lojas, pdv em todas e fiscal só na matriz, quanto fica?'],
            'só em uma (control)' => ['tenho 3 lojas, pdv em todas e fiscal só em uma, quanto fica?'],
            'fiscal apenas... na principal' => ['3 lojas, pdv em todas, fiscal na principal, qual o valor?'],
        ];
    }
}
