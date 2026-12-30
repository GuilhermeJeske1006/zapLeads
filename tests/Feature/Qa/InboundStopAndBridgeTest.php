<?php

namespace Tests\Feature\Qa;

use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\OptOutDetector;
use App\Services\Prospecting\ContactPermissionService;
use App\Services\Prospecting\OwnerBridge;
use App\Support\AutomaticReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Stop and data erasure requests, and the owner who writes after the front desk said stop. */
class InboundStopAndBridgeTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const OWNER = '+5547991112233';

    #[DataProvider('neverBlocksUnread')]
    public function test_without_the_classifier_only_a_clear_request_blocks(string $text): void
    {
        $this->classifierFails();

        $this->assertNull(app(OptOutDetector::class)->kind($text));
    }

    public static function neverBlocksUnread(): array
    {
        return [
            ['me liga amanhã'], ['não me liga agora, me liga amanhã'], ['não me chama de senhor'],
            ['o sistema apaga meus dados sozinho?'], ['dá pra excluir meu cadastro depois?'],
            ['vocês fazem propaganda da loja?'], ['o sistema bloqueia cliente que dá trote?'], ['para o delivery serve?'],
        ];
    }

    #[DataProvider('clearRequests')]
    public function test_a_clear_request_blocks_even_without_the_classifier(string $text): void
    {
        $this->classifierFails();

        $this->assertSame(OptOutDetector::STOP_ALL, app(OptOutDetector::class)->kind($text));
    }

    public static function clearRequests(): array
    {
        return [
            ['para'], ['Para!'], ['apaga meus dados'], ['não entre mais em contato'], ['me tira daí'],
            ['vou denunciar no procon, quem autorizou vcs a me mandar mensagem?'],
        ];
    }

    public function test_a_person_is_not_read_as_an_auto_message(): void
    {
        foreach (['estamos fechados na segunda, me chama terça', 'o cliente entra no link para fazer seu pedido'] as $text) {
            $this->assertFalse(AutomaticReply::is($text), $text);
        }
        foreach (['Estamos fechados no momento. Abrimos às 18h.', 'Desculpe, não entendi. Digite uma opção válida.',
            'Olá 😃 Obrigado por entrar em contato com a Lanches do Zé! Em que posso ajudar?'] as $text) {
            $this->assertTrue(AutomaticReply::is($text), $text);
        }
    }

    public function test_erasing_the_data_stops_every_message_and_opens_a_privacy_case(): void
    {
        [$lead, $channel] = $this->scene();

        $conversation = $this->inbound($channel, $lead->telefone_e164, 'apaga meus dados');

        $case = HandoffCase::sole();
        $this->assertSame(['privacidade', 'blocked'], [$case->motivo, $conversation->status]);
        $this->assertNotNull($lead->fresh()->opted_out_at);
        $this->assertStringContainsString($case->protocolo, Message::where('sender', 'user')->sole()->message);
        $this->assertTrue(app(ContactPermissionService::class)->blocks($lead->empresa_id, $lead->telefone_e164));
        Queue::assertNotPushed(AutoRespondJob::class);
    }

    public function test_erasure_asked_after_a_stop_still_reaches_a_person(): void
    {
        [$lead, $channel] = $this->scene();
        $this->inbound($channel, $lead->telefone_e164, 'para');
        $this->assertSame(0, HandoffCase::count());

        $this->inbound($channel, $lead->telefone_e164, 'e apaga meu número');

        $this->assertSame('privacidade', HandoffCase::sole()->motivo);
        $this->assertSame(1, Message::where('sender', 'user')->count(), 'only the first stop was confirmed');
    }

    public function test_the_owner_is_answered_after_the_front_desk_said_stop(): void
    {
        [$lead, $channel] = $this->scene();
        $code = app(OwnerBridge::class)->codeFor($lead);
        $desk = $this->inbound($channel, $lead->telefone_e164, 'não mandem mais mensagem aqui por favor');

        $owner = $this->inbound($channel, self::OWNER, "Olá! Sou responsável e quero saber mais. Código {$code}");

        $this->assertSame([$lead->id, 'active'], [$owner->lead_id, $owner->status]);
        $this->assertNull($lead->fresh()->opted_out_at);
        $this->assertSame('blocked', $desk->fresh()->status);
        $this->assertTrue(app(ContactPermissionService::class)->blocks($lead->empresa_id, $lead->telefone_e164));
        Queue::assertPushed(AutoRespondJob::class, 1);
    }

    public function test_a_lead_opted_out_with_no_blocked_number_stays_opted_out(): void
    {
        [$lead, $channel] = $this->scene();
        $code = app(OwnerBridge::class)->codeFor($lead);
        $lead->update(['opted_out_at' => now()]);

        $owner = $this->inbound($channel, self::OWNER, "Quero saber mais. Código {$code}");

        $this->assertNull($owner->lead_id);
        $this->assertNotNull($lead->fresh()->opted_out_at);
    }

    /** @return array{0: Lead, 1: WhatsAppChannel} */
    private function scene(): array
    {
        $this->classifierFails();
        $this->fakeWuzapi();
        Queue::fake([AutoRespondJob::class]);
        $empresa = $this->empresa(['bot_ativo' => true]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa);
        $this->approached($lead);

        return [$lead, $channel];
    }

    private function inbound(WhatsAppChannel $channel, string $from, string $text): Conversation
    {
        return app(InboundMessageService::class)->store($channel, $from, $text, uniqid('in-', true), null)->conversation->fresh();
    }

    private function classifierFails(): void
    {
        $this->partialMock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('classificarRespostaProspeccao')->andReturn(null));
    }
}
