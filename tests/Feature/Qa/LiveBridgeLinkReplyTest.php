<?php

namespace Tests\Feature\Qa;

use App\Models\Empresa;
use App\Services\Prospecting\ProspectingPlaybook;
use Tests\TestCase;

/** Real Claude: a front desk got "one question + owner bridge link" refused as two questions, ending in a handover. */
class LiveBridgeLinkReplyTest extends TestCase
{
    public function test_the_bridge_links_query_string_is_not_a_second_question(): void
    {
        $playbook = ProspectingPlaybook::for(new Empresa(['playbook_prospeccao' => ['chave' => ProspectingPlaybook::VEDDI]]));
        $reply = 'Entendi! Consegue encaminhar para a dona? Ao tocar, abre a conversa: https://wa.me/5547900000002?text=Oi%2C%20Ana';

        $this->assertNotContains('multiple_questions', $playbook->replyViolations($reply, 'Sou a recepcionista.'));
        $this->assertContains('multiple_questions', $playbook->replyViolations('Consegue encaminhar? Ou prefere me passar o nome? https://wa.me/5547900000002?text=Oi', 'Oi'));
    }
}
