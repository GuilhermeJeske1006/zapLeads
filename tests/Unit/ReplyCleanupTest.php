<?php

namespace Tests\Unit;

use App\Services\Prospecting\ReplyCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReplyCleanupTest extends TestCase
{
    #[DataProvider('replies')]
    public function test_it_takes_out_only_what_a_contact_must_not_read(string $reply, string $expected): void
    {
        $this->assertSame($expected, ReplyCleanup::clean($reply));
    }

    public static function replies(): array
    {
        $link = 'https://wa.me/5547900000000?text=Ol%C3%A1.%20C%C3%B3digo%20S46M5B';

        return [
            'can not reach a number' => [
                'Obrigado pelo número. Não consigo entrar em contato por ele, então o melhor caminho é o link que mandei: é só o dono tocar nele.',
                'Obrigado pelo número. O melhor caminho é o link que mandei: é só o dono tocar nele.',
            ],
            'only who writes to us' => [
                "Valeu pela ajuda. Como só falamos com quem nos procura, pode pedir pro Carlos tocar neste link? {$link}",
                "Valeu pela ajuda. Pode pedir pro Carlos tocar neste link? {$link}",
            ],
            'a talk that never happened' => [
                'Aqui é a Ana da Veddi. Falei com a pizzaria pelo WhatsApp e iFood. Pode encaminhar?',
                'Aqui é a Ana da Veddi. Pode encaminhar?',
            ],
            'nothing left' => ['Só respondemos quem nos chama.', 'Anotado, valeu pela ajuda!'],
            'other limits stay' => ['Não consigo confirmar esse detalhe por aqui.', 'Não consigo confirmar esse detalhe por aqui.'],
            'ordinary talk stays' => ['O cliente fala com a loja e só paga no PIX.', 'O cliente fala com a loja e só paga no PIX.'],
        ];
    }
}
