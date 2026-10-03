<?php

namespace Tests\Unit;

use App\Support\VCard;
use PHPUnit\Framework\TestCase;

class VCardTest extends TestCase
{
    public function test_reads_the_name_and_prefers_the_whatsapp_id(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nN:Souza;Carla;;;\r\nFN:Carla Souza\r\n"
            . "item1.TEL;waid=5547996918841:+55 47 99691-8841\r\nitem1.X-ABLabel:Celular\r\n"
            . "TEL;type=WORK:(47) 3333-4444\r\nEND:VCARD";

        $this->assertSame(['nome' => 'Carla Souza', 'telefones' => ['+5547996918841', '(47) 3333-4444']], VCard::parse($card));
    }

    public function test_folded_lines_and_escaped_commas(): void
    {
        $card = "BEGIN:VCARD\nFN:Souza\\, Carla\nTEL;type=CELL:+55 47\n  99691-8841\nEND:VCARD";

        $this->assertSame(['nome' => 'Souza, Carla', 'telefones' => ['+55 47 99691-8841']], VCard::parse($card));
    }

    public function test_a_card_without_phone_or_name(): void
    {
        $this->assertSame(['nome' => null, 'telefones' => []], VCard::parse("BEGIN:VCARD\nVERSION:3.0\nEND:VCARD"));
        $this->assertSame(['nome' => null, 'telefones' => []], VCard::parse(''));
    }
}
