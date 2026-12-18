<?php

namespace Tests\Unit;

use App\Services\WhatsApp\ConversationTone;
use PHPUnit\Framework\TestCase;

class ConversationToneTest extends TestCase
{
    public function test_stock_closings_are_removed_without_erasing_useful_information(): void
    {
        foreach ([
            'Se não fizer sentido, me avisa que não mando mais.',
            'Se não fizer sentido, me avisa aqui que não mando mais.',
            'Se algo nesse pedido não saiu como esperado, me conta aqui.',
            'Qualquer dúvida, é só me chamar.',
            'Fico à disposição!',
        ] as $closing) {
            $this->assertSame('Saiu o pedido!', ConversationTone::finish("Saiu o pedido!\n".$closing));
        }
        foreach ([
            'O pedido está pronto. Me avisa quando chegar?',
            'Se o Pix não aparecer, me manda o horário do pedido.',
            'Combinado, não envio mais ofertas.',
            "O cadastro é aqui.\nhttps://app.veddi.com.br/cadastro",
            'O erro aparece quando você clica em "Fico à disposição"?',
        ] as $answer) {
            $this->assertSame($answer, ConversationTone::finish($answer));
        }
    }
}
