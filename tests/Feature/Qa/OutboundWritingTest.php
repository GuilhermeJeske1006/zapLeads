<?php

namespace Tests\Feature\Qa;

use App\Services\AIService;
use App\Services\Prospecting\OutreachWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** QA: Veddi's playbook holds in every message the writer produces. */
class OutboundWritingTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_a_callback_does_not_introduce_again_nor_set_a_time(): void
    {
        $this->assertNull($this->writeCallback('Oi! Sou a Ana da Veddi. Posso continuar nossa conversa?'));
        $this->assertNull($this->writeCallback('Oi! Que tal amanhã às 10h para eu te mostrar?'));
    }

    public function test_a_callback_that_follows_the_playbook_goes_out(): void
    {
        $text = 'Oi! Você pediu pra eu voltar a falar. Ainda faz sentido ver os pedidos pelo WhatsApp?';

        $this->assertSame($text, $this->writeCallback($text));
    }

    private function writeCallback(string $written): ?string
    {
        $empresa = $this->empresa(['playbook_prospeccao' => ['chave' => 'veddi', 'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195']]);
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('gerarFollowUp')->andReturn($written);
        $this->app->instance(AIService::class, $ai);

        return app(OutreachWriter::class)->callbackMessage($this->lead($empresa));
    }
}
