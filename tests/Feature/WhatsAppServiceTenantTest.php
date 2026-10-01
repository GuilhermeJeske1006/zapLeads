<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppServiceTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_opt_out_in_one_empresa_does_not_block_another(): void
    {
        $this->fakeWuapi();
        $empresaA = $this->empresa();
        $empresaB = $this->empresa();
        $channelB = $this->channel($empresaB, 'acc_b');
        $this->optedOutLead($empresaA, '5547911112222');

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresaB->id, $channelB);

        $this->assertTrue($result['success']);
        $this->assertSame('wmsg_1', $result['data']['sid']);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('message_logs', ['empresa_id' => $empresaB->id, 'status' => 'success']);
    }

    public function test_opted_out_lead_is_not_messaged_by_its_own_empresa(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $this->optedOutLead($empresa, '5547911112222');

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $channel);

        $this->assertSame('opted_out', $result['error']);
        Http::assertNothingSent();
    }

    public function test_opted_out_lead_does_not_receive_images(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $this->optedOutLead($empresa, '5547911112222');

        $result = $this->service()->sendImageMessage('5547911112222', 'https://example.com/foto.jpg', '', $empresa->id, $channel);

        $this->assertSame('opted_out', $result['error']);
        Http::assertNothingSent();
    }

    public function test_empresa_without_channel_does_not_send(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id);

        $this->assertSame('no_channel', $result['error']);
        Http::assertNothingSent();
    }

    public function test_channel_of_another_empresa_is_refused(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $this->channel($empresa, 'acc_own');
        $otherChannel = $this->channel($this->empresa(), 'acc_other');

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $otherChannel);

        $this->assertSame('no_channel', $result['error']);
        Http::assertNothingSent();
    }

    public function test_sends_from_empresa_default_channel_when_none_given(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $this->channel($empresa, 'acc_other', isDefault: false);
        $this->channel($empresa, 'acc_default', isDefault: true);

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request['accountId'] === 'acc_default');
    }

    public function test_legacy_twilio_channel_falls_back_to_the_linked_default(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $legacy = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo',
            'numero' => 'whatsapp:+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
        $this->channel($empresa, 'acc_new', isDefault: false);

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $legacy);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request['accountId'] === 'acc_new');
    }

    public function test_channel_not_linked_to_wuapi_does_not_send(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $legacy = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo',
            'numero' => 'whatsapp:+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $legacy);

        $this->assertSame('channel_not_linked', $result['error']);
        Http::assertNothingSent();
    }

    public function test_opt_out_matches_lead_saved_in_another_format(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $this->optedOutLead($empresa, '+55 47 99280-1006');

        $result = $this->service()->sendTextMessage('554792801006', 'Oi', $empresa->id, $channel);

        $this->assertSame('opted_out', $result['error']);
        Http::assertNothingSent();
    }

    public function test_sends_text_to_the_canonical_number_without_prefix(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa, 'acc_1');

        $this->assertTrue($this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel)['success']);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.wuapi.dev/v1/messages'
            && $request->hasHeader('Authorization', 'Bearer wu_live_test')
            && $request['accountId'] === 'acc_1'
            && $request['to'] === '+5547992801006'
            && $request['type'] === 'text'
            && $request['text'] === 'Oi');
    }

    public function test_send_of_a_message_row_is_idempotent_and_carries_its_id(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $message = $this->messageRow($empresa, $channel);

        $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel, $message);

        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', "msg-{$message->id}")
            && $request['metadata'] === ['empresa_id' => (string) $empresa->id, 'message_id' => (string) $message->id]);
    }

    public function test_image_goes_as_media_with_caption(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendImageMessage('(47) 99280-1006', 'https://example.com/foto.jpg', 'Nosso catálogo', $empresa->id, $channel);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request['type'] === 'image'
            && $request['media'] === ['url' => 'https://example.com/foto.jpg']
            && $request['text'] === 'Nosso catálogo');
    }

    public function test_hidden_number_is_sent_as_it_came(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $this->assertTrue($this->service()->sendTextMessage('lid:201843727138927', 'Oi', $empresa->id, $channel)['success']);

        Http::assertSent(fn (Request $request) => $request['to'] === 'lid:201843727138927');
    }

    public function test_templates_are_not_sent_on_a_linked_device(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendContentTemplate('(47) 99280-1006', 'HX123', ['1' => 'Carla'], $empresa->id, $channel);

        $this->assertSame('templates_not_supported', $result['error']);
        Http::assertNothingSent();
    }

    public function test_unreadable_phone_is_not_sent(): void
    {
        $this->fakeWuapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('99280-10', 'Oi', $empresa->id, $channel);

        $this->assertSame('invalid_phone', $result['error']);
        Http::assertNothingSent();
    }

    public function test_api_refusal_returns_its_code_and_is_logged(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/messages' => Http::response(['code' => 'account_not_ready', 'message' => 'The account is not ready.'], 409)]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertFalse($result['success']);
        $this->assertSame('account_not_ready', $result['code']);
        $this->assertNull($result['retry_after']);
        $this->assertDatabaseHas('message_logs', ['empresa_id' => $empresa->id, 'status' => 'failed']);
    }

    public function test_rate_limit_returns_when_to_retry(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/messages' => Http::response(['code' => 'rate_limited', 'message' => 'Slow down.'], 429, ['Retry-After' => '30'])]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertSame('rate_limited', $result['code']);
        $this->assertSame(30, $result['retry_after']);
    }

    public function test_unreachable_api_is_retried_later(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/*' => Http::failedConnection()]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertSame('connection_failed', $result['code']);
        $this->assertSame(WhatsAppService::RETRY_AFTER_DEFAULT, $result['retry_after']);
    }

    private function service(): WhatsAppService
    {
        return app(WhatsAppService::class);
    }

    private function messageRow(Empresa $empresa, WhatsAppChannel $channel): Message
    {
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'telefone' => '5547992801006', 'whatsapp_channel_id' => $channel->id, 'status' => 'active',
        ]);

        return Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text', 'status' => 'sending']);
    }

    private function optedOutLead(Empresa $empresa, string $telefone): Lead
    {
        return Lead::create([
            'empresa_id'   => $empresa->id,
            'nome'         => 'Cliente',
            'telefone'     => $telefone,
            'opted_out_at' => now(),
        ]);
    }

    private function empresa(): Empresa
    {
        return Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Empresa']);
    }

    private function channel(Empresa $empresa, ?string $accountId = null, bool $isDefault = true): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id'       => $empresa->id,
            'wuapi_account_id' => $accountId ?? 'acc_' . uniqid(),
            'nome'             => 'Vendas',
            'is_default'       => $isDefault,
            'ativo'            => true,
        ]);
    }
}
