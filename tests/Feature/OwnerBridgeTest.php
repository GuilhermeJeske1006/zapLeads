<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\ContactRoleReader;
use App\Services\Prospecting\OwnerBridge;
use App\Services\Prospecting\ReplyPlaybook;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The front desk forwards a link; the owner writes through it and the bot talks to them as the owner. */
class OwnerBridgeTest extends TestCase
{
    use RefreshDatabase;

    private const FRONT_DESK = '+5547996918841';
    private const OWNER = '+5547991112233';

    private Empresa $empresa;
    private WhatsAppChannel $channel;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['services.bot.typing_max_seconds' => 0, 'prospecting.require_permission' => true]);
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'bot_ativo' => true]);
        $this->channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7',
            'webhook_hmac_key' => str_repeat('k', 32), 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
        $this->lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria Bella Napoli', 'telefone' => self::FRONT_DESK, 'source' => 'internet',
            'status' => 'abordado', 'decisor_nome' => 'CARLA SOUZA DA SILVA', 'estrategia' => 'pedir_indicacao',
            'canal_responsavel_id' => $this->channel->id,
        ]);
        LeadContact::create([
            'lead_id' => $this->lead->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '(47) 99691-8841',
            'valor_e164' => self::FRONT_DESK, 'line_type' => 'mobile', 'origem' => 'overture', 'origens' => ['overture'],
            'tem_whatsapp' => true, 'business_name' => 'Pizzaria Bella Napoli', 'confianca' => 40, 'is_primary' => true,
        ]);
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi! Quem cuida dos pedidos por aí?']);
    }

    public function test_the_link_opens_the_leads_commercial_number_with_its_code(): void
    {
        $bridge = app(OwnerBridge::class);
        $link = $bridge->linkFor($this->lead);
        $code = $this->lead->fresh()->ponte_codigo;

        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{6}$/', $code);
        $this->assertStringStartsWith('https://wa.me/5547900000001?text=', $link);
        $this->assertStringContainsString(rawurlencode("Código {$code}"), $link);
        // Issued once.
        $this->assertSame($link, $bridge->linkFor($this->lead->fresh()));

        // The official number never takes a prospect's owner.
        $this->channel->update(['funcao' => WhatsAppChannel::FUNCAO_OFICIAL]);
        $this->assertNull($bridge->linkFor($this->lead->fresh()));
    }

    public function test_where_permission_is_required_the_front_desk_is_asked_to_forward_the_link(): void
    {
        $conversation = $this->conversation(self::FRONT_DESK, 'Pizzaria Bella Napoli');
        $playbook = ReplyPlaybook::for($conversation);

        $this->assertTrue($playbook['gatekeeper']);
        $this->assertStringStartsWith('https://wa.me/5547900000001', $playbook['bridge_link']);
        $this->assertStringContainsString("LINK_PARA_O_RESPONSAVEL: {$playbook['bridge_link']}", $playbook['system']);
        $this->assertStringContainsString('em vez de pedir o número de quem decide', $playbook['system']);

        config(['prospecting.require_permission' => false]);
        $playbook = ReplyPlaybook::for($conversation);
        $this->assertStringContainsString('Se a pessoa preferir não passar o número', $playbook['system']);
    }

    public function test_a_reply_may_carry_the_link_exactly_but_no_other_whatsapp_link(): void
    {
        $conversation = $this->conversation(self::FRONT_DESK, 'Pizzaria Bella Napoli');
        $link = ReplyPlaybook::for($conversation)['bridge_link'];
        $this->fakeClaude([
            $this->reply("Pode encaminhar este link para quem cuida dos pedidos? {$link}"),
            $this->reply('Pode encaminhar para quem cuida? https://wa.me/5547988887777'),
            $this->reply('Pode encaminhar para quem cuida? https://wa.me/5547988887777'),
        ]);
        $ai = app(AIService::class);

        $this->assertStringContainsString($link, $ai->conduzirProspeccao($conversation, ReplyPlaybook::for($conversation))['mensagem']);
        $this->assertSame('', $ai->conduzirProspeccao($conversation, ReplyPlaybook::for($conversation))['mensagem']);
    }

    public function test_the_owner_writing_through_the_link_joins_the_lead_as_the_owner(): void
    {
        $code = app(OwnerBridge::class)->codeFor($this->lead);

        $message = app(InboundMessageService::class)->store($this->channel, self::OWNER, "Olá! Sou responsável pela Pizzaria Bella Napoli e quero saber mais. Código {$code}", 'wamid-1', 'Carla', dispatchAutoReply: false);
        app(InboundMessageService::class)->process($message->fresh(), false);

        $conversation = $message->conversation->fresh();
        $lead = $this->lead->fresh();
        $this->assertSame($lead->id, $conversation->lead_id);
        $this->assertSame([ContactRoleReader::DONO, ContactRoleReader::DONO], [$conversation->papel_declarado, $conversation->papel_contato]);
        $contact = $lead->contacts()->where('valor_e164', self::OWNER)->first();
        $this->assertContains(OwnerBridge::ORIGEM, $contact->origens);
        $this->assertStringContainsString($code, $contact->evidencia);
        // The owner's number is now the lead's primary, and the bot sells to them.
        $this->assertSame(self::OWNER, $lead->telefone_e164);
        $playbook = ReplyPlaybook::for($conversation);
        $this->assertFalse($playbook['gatekeeper']);
        $this->assertSame('dono', $playbook['papel']);
        $this->assertNull($playbook['bridge_link']);
    }

    public function test_a_code_of_a_discarded_lead_or_on_the_official_number_joins_nothing(): void
    {
        $code = app(OwnerBridge::class)->codeFor($this->lead);
        $this->lead->update(['status' => 'descartado']);

        $message = app(InboundMessageService::class)->store($this->channel, self::OWNER, "Código {$code}", 'wamid-2', null, dispatchAutoReply: false);
        $this->assertNull(app(OwnerBridge::class)->claim($message->fresh()));

        $this->lead->update(['status' => 'abordado']);
        $this->channel->update(['funcao' => WhatsAppChannel::FUNCAO_OFICIAL]);
        $this->assertNull(app(OwnerBridge::class)->claim($message->fresh()));
        $this->assertNull($message->conversation->fresh()->lead_id);
    }

    private function conversation(string $phone, ?string $perfil): Conversation
    {
        return Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'telefone' => $phone, 'perfil_nome' => $perfil,
            'whatsapp_channel_id' => $this->channel->id, 'status' => 'active',
        ]);
    }

    /** @param list<Response> $responses */
    private function fakeClaude(array $responses): void
    {
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($responses))]), 'maxRetries' => 0],
        ));
    }

    private function reply(string $mensagem): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => json_encode(['leitura' => '', 'etapa' => 'abertura', 'mensagem' => $mensagem, 'papel_declarado' => 'nenhum'])]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ]));
    }
}
