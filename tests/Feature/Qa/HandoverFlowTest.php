<?php

namespace Tests\Feature\Qa;

use Anthropic\Client as AnthropicClient;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Models\SalesMaterial;
use App\Models\WhatsAppChannel;
use App\Services\Handoff\HandoffService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\PlaybookConversation;
use App\Services\Prospecting\ReplyPlaybook;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Handover and bot-state cases of Veddi's playbook, with Claude and WhatsApp faked. */
class HandoverFlowTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const PLAYBOOK = [
        'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
        'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
    ];

    /** @var array<string, mixed> what the next reply answers, over the defaults */
    private array $reply = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->fakeClaude();
        $this->app->setLocale('pt_BR');
        // Inside business and escalation hours.
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 30)->setTime(10, 0)->utc());
    }

    public function test_a_privacy_request_under_the_playbook_gives_the_contact_the_protocol(): void
    {
        [, $channel, $lead] = $this->real();

        $this->inbound($channel, $lead, 'Quero que apaguem meus dados');

        $case = HandoffCase::sole();
        $this->assertSame('privacidade', $case->motivo);
        $this->assertStringContainsString($case->protocolo, $this->lastAnswer()->message);
    }

    public function test_an_image_goes_with_its_own_caption_not_with_the_experiment_question(): void
    {
        Storage::fake(SalesMaterial::DISK);
        Storage::disk(SalesMaterial::DISK)->put('materials/pedidos.png', 'png');
        [$empresa, $channel, $lead] = $this->real();
        $material = SalesMaterial::create(['empresa_id' => $empresa->id, 'titulo' => 'Pedidos', 'descricao' => 'Painel de pedidos', 'path' => 'materials/pedidos.png']);
        $this->reply = ['mensagem' => 'Olha como os pedidos aparecem no painel.', 'etapa' => 'convite', 'dor_confirmada' => true, 'material_id' => $material->id];

        $conversation = $this->inbound($channel, $lead, 'Perco pedido no pico, me mostra como é');

        $answer = $this->lastAnswer();
        $this->assertSame('image', $answer->type);
        $this->assertSame('Olha como os pedidos aparecem no painel.', $answer->message);
        $this->assertArrayNotHasKey('convite', $conversation->fresh()->qualificacao ?? []);
    }

    public function test_automatic_messages_never_add_up_to_a_triage(): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        $talk = app(PlaybookConversation::class);
        $robot = ['etapa' => 'automatica', 'intencao_incerta' => true];

        $this->assertNull($talk->decide($conversation, $robot));
        $this->assertNull($talk->decide($conversation->fresh(), $robot));
    }

    public function test_after_a_triage_one_unclear_message_does_not_hand_over_again(): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        $talk = app(PlaybookConversation::class);
        $unclear = ['etapa' => 'diagnostico', 'intencao_incerta' => true];

        $this->assertNull($talk->decide($conversation, $unclear));
        $this->assertSame('sem_fonte', $talk->decide($conversation->fresh(), $unclear)['motivo']);
        $this->assertNull($talk->decide($conversation->fresh(), $unclear));
    }

    public function test_a_closed_demo_request_no_longer_waits_for_a_day(): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'Quero uma demonstração');
        $talk = app(PlaybookConversation::class);
        $this->assertSame('demonstracao', $talk->rules($conversation->fresh(), 'quinta à tarde')['motivo'] ?? null);

        app(HandoffService::class)->close(HandoffCase::sole(), HandoffCase::DEVOLVIDO);

        $this->assertNull($talk->rules($conversation->fresh(), 'amanhã passo aí'));
    }

    public function test_a_day_and_period_sent_in_two_messages_reach_the_seller_together(): void
    {
        [, $channel, $lead] = $this->real();
        $this->inbound($channel, $lead, 'Quero uma demonstração');
        $this->inbound($channel, $lead, 'pode ser quinta', reply: false);
        $this->inbound($channel, $lead, 'de manhã');

        $preference = HandoffCase::sole()->detalhes['preferencia'];
        $this->assertStringContainsString('quinta', $preference);
        $this->assertStringContainsString('de manhã', $preference);
    }

    public function test_the_full_ai_flow_line_does_not_contradict_the_playbook(): void
    {
        [, $channel, $lead] = $this->real(['bot_fluxo_completo_ia' => true]);
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);

        $this->assertStringNotContainsString('FLUXO COMPLETO PELA IA ATIVO', ReplyPlaybook::for($conversation)['system']);
    }

    /** 15 minutes for a grave case is shorter than the 30 of the alert sent when it was opened. */
    public function test_an_urgent_case_nobody_took_is_told_again(): void
    {
        [$empresa, $channel, $lead] = $this->real(['notificar_dono_whatsapp' => true, 'notificar_dono_telefone' => '+5547988887777']);
        $conversation = $this->inbound($channel, $lead, 'Quero que apaguem meus dados');
        $this->assertSame('alta', HandoffCase::sole()->gravidade);
        $toOwner = fn () => Http::recorded(fn ($r) => str_contains((string) ($r['Phone'] ?? ''), '47988887777'))->count();
        $before = $toOwner();
        $this->assertSame(1, $before);

        $this->travel(16)->minutes();

        $this->assertSame(1, app(HandoffService::class)->escalateDue());
        $this->assertSame($before + 1, $toOwner());
    }

    /** The history's timestamps ("enviada em 2026-12-30 10:59") are not facts the reply may quote. */
    public function test_an_invented_price_is_not_accepted_because_the_clock_shows_the_same_number(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setTime(10, 59)->utc());
        [, $channel, $lead] = $this->real();
        $this->reply = ['mensagem' => 'Custa R$59 por mês.'];

        $this->inbound($channel, $lead, 'Quanto custa?');

        $this->assertStringNotContainsString('R$59', $this->lastAnswer()->message);
    }

    // Helpers

    /** @return array{0: Empresa, 1: WhatsAppChannel, 2: Lead} */
    private function real(array $attributes = []): array
    {
        $empresa = $this->empresa($attributes + ['nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => self::PLAYBOOK]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa, ['estrategia' => 'direto']);
        $this->approached($lead);

        return [$empresa, $channel, $lead];
    }

    private function inbound(WhatsAppChannel $channel, Lead $lead, string $text, bool $reply = true): Conversation
    {
        return app(InboundMessageService::class)
            ->store($channel, $lead->telefone_e164, $text, uniqid('in-', true), null, dispatchAutoReply: $reply)
            ->conversation->fresh();
    }

    private function lastAnswer(): Message
    {
        return Message::where('sender', 'user')->latest('id')->firstOrFail();
    }

    private function fakeClaude(): void
    {
        $handler = function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);
            $data = in_array('etapa', $schema, true) ? $this->reply + [
                'mensagem' => 'Entendi. Como vocês recebem os pedidos hoje?', 'etapa' => 'diagnostico',
                'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false,
                'dor_confirmada' => false, 'dificuldade' => '', 'modulo' => '', 'objecao' => '', 'preferencia' => '',
                'proximo_passo' => '', 'destino' => 'nenhum', 'motivo_repasse' => 'nenhum', 'intencao_incerta' => false,
            ] : ['intencao' => 'other'];

            return new FulfilledPromise(new Response(200, ['content-type' => 'application/json'], json_encode([
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
            ])));
        };

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => HandlerStack::create($handler)]), 'maxRetries' => 0],
        ));
    }
}
