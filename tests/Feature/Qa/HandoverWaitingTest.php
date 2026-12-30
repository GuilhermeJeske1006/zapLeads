<?php

namespace Tests\Feature\Qa;

use App\Models\Conversation;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\InboundMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** After the handover the bot stays paused, but a contact who writes again is told the person knows. */
class HandoverWaitingTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const PLAYBOOK = [
        'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
        'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
    ];

    private const ACK = 'Já avisei o vendedor, obrigada pela mensagem!';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->mock(AIService::class)->shouldIgnoreMissing();
        $this->app->setLocale('pt_BR');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 30)->setTime(10, 0)->utc());
    }

    public function test_the_contact_is_told_once_that_the_seller_knows(): void
    {
        [$channel, $lead] = $this->handedOver();

        $this->inbound($channel, $lead, 'e ai?');
        $this->inbound($channel, $lead, 'alguem ai?');

        $this->assertSame(1, Message::where('message', self::ACK)->where('status', '!=', 'failed')->count());
        $this->assertSame(self::ACK, $this->lastAnswer());
    }

    public function test_a_closing_word_does_not_spend_the_one_answer(): void
    {
        [$channel, $lead] = $this->handedOver();

        foreach (['ok', 'Ok, obrigado!', '👍'] as $closer) {
            $this->inbound($channel, $lead, $closer);
        }
        $this->assertSame(0, Message::where('message', self::ACK)->count());

        $this->inbound($channel, $lead, 'ok, mas quando vão me chamar?');
        $this->assertSame(self::ACK, $this->lastAnswer());
    }

    public function test_nothing_is_said_to_an_away_message_or_once_a_person_took_over(): void
    {
        [$channel, $lead] = $this->handedOver();

        $this->inbound($channel, $lead, 'Agradecemos seu contato! Responderemos em breve.');
        $this->assertSame(0, Message::where('message', self::ACK)->count());

        Conversation::firstOrFail()->takeOver();
        $this->inbound($channel, $lead, 'e ai?');
        $this->assertSame(0, Message::where('message', self::ACK)->count());
    }

    public function test_the_bot_does_not_claim_to_have_told_anyone_when_the_notice_never_left(): void
    {
        [$channel, $lead] = $this->handedOver();
        $case = HandoffCase::firstOrFail();
        $case->update(['detalhes' => array_diff_key($case->detalhes, ['notificado_em' => 1])]);

        $this->inbound($channel, $lead, 'e ai?');

        $this->assertSame(0, Message::where('message', self::ACK)->count());
    }

    /** @return array{WhatsAppChannel, Lead} */
    private function handedOver(): array
    {
        $empresa = $this->empresa(['nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => self::PLAYBOOK]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa, ['estrategia' => 'direto']);
        $this->approached($lead);
        $this->inbound($channel, $lead, 'consegue fazer um desconto pra mim?');
        $this->assertNotEmpty(HandoffCase::firstOrFail()->detalhes['notificado_em'] ?? null);

        return [$channel, $lead];
    }

    private function inbound(WhatsAppChannel $channel, Lead $lead, string $text): void
    {
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, $text, 'm-' . uniqid(), 'Rafa');
    }

    private function lastAnswer(): ?string
    {
        return Message::where('sender', 'user')->latest('id')->value('message');
    }
}
