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
        $this->fakeWuzapi();
        $empresaA = $this->empresa();
        $empresaB = $this->empresa();
        $channelB = $this->channel($empresaB, 'acc_b');
        $this->optedOutLead($empresaA, '5547911112222');

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresaB->id, $channelB);

        $this->assertTrue($result['success']);
        $this->assertStringStartsWith('3EB0', $result['data']['id']);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('message_logs', ['empresa_id' => $empresaB->id, 'status' => 'success']);
    }

    public function test_opted_out_lead_is_not_messaged_by_its_own_empresa(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $this->optedOutLead($empresa, '5547911112222');

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $channel);

        $this->assertSame('opted_out', $result['error']);
        Http::assertNothingSent();
    }

    public function test_opted_out_lead_does_not_receive_images(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $this->optedOutLead($empresa, '5547911112222');

        $result = $this->service()->sendImageMessage('5547911112222', 'https://example.com/foto.jpg', '', $empresa->id, $channel);

        $this->assertSame('opted_out', $result['error']);
        Http::assertNothingSent();
    }

    public function test_empresa_without_channel_does_not_send(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id);

        $this->assertSame('no_channel', $result['error']);
        Http::assertNothingSent();
    }

    public function test_channel_of_another_empresa_is_refused(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $this->channel($empresa, 'acc_own');
        $otherChannel = $this->channel($this->empresa(), 'acc_other');

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $otherChannel);

        $this->assertSame('no_channel', $result['error']);
        Http::assertNothingSent();
    }

    public function test_sends_from_empresa_default_channel_when_none_given(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $this->channel($empresa, 'acc_other', isDefault: false);
        $this->channel($empresa, 'acc_default', isDefault: true);

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Token', 'token-acc_default'));
    }

    public function test_legacy_twilio_channel_falls_back_to_the_linked_default(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $legacy = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo',
            'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
        $this->channel($empresa, 'acc_new', isDefault: false);

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $legacy);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Token', 'token-acc_new'));
    }

    public function test_channel_without_wuzapi_instance_does_not_send(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $legacy = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo',
            'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);

        $result = $this->service()->sendTextMessage('5547911112222', 'Oi', $empresa->id, $legacy);

        $this->assertSame('channel_not_linked', $result['error']);
        Http::assertNothingSent();
    }

    public function test_opt_out_matches_lead_saved_in_another_format(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $this->optedOutLead($empresa, '+55 47 99280-1006');

        $result = $this->service()->sendTextMessage('554792801006', 'Oi', $empresa->id, $channel);

        $this->assertSame('opted_out', $result['error']);
        Http::assertNothingSent();
    }

    public function test_sends_text_with_the_channel_token_to_the_canonical_number(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa, 'acc_1');

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertSame('sent', $result['data']['status']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'http://wuzapi.test/chat/send/text'
            && $request->hasHeader('Token', 'token-acc_1')
            && $request['Phone'] === '5547992801006'
            && $request['Body'] === 'Oi'
            && str_starts_with($request['Id'], '3EB0'));
    }

    public function test_a_message_row_gets_its_whatsapp_id_before_the_send_and_keeps_it_on_retry(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $message = $this->messageRow($empresa, $channel);

        $first = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel, $message);
        $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel, $message->fresh());

        $id = WhatsAppService::messageIdFor($message);
        $this->assertSame([$id, $id], [$first['data']['id'], $message->fresh()->provider_message_id]);
        $this->assertMatchesRegularExpression('/^3EB0[0-9A-F]{18}$/', $id);
        $this->assertSame(2, Http::recorded(fn (Request $request) => $request['Id'] === $id)->count());
    }

    public function test_image_goes_by_url_with_caption(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendImageMessage('(47) 99280-1006', 'https://example.com/foto.jpg', 'Nosso catálogo', $empresa->id, $channel);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/chat/send/image'
            && $request['Image'] === 'https://example.com/foto.jpg'
            && $request['Caption'] === 'Nosso catálogo');
    }

    public function test_hidden_number_is_sent_as_a_lid_jid(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $this->assertTrue($this->service()->sendTextMessage('lid:201843727138927', 'Oi', $empresa->id, $channel)['success']);

        Http::assertSent(fn (Request $request) => $request['Phone'] === '201843727138927@lid');
    }

    public function test_templates_are_not_sent_on_a_linked_device(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendContentTemplate('(47) 99280-1006', 'HX123', ['1' => 'Carla'], $empresa->id, $channel);

        $this->assertSame('templates_not_supported', $result['error']);
        Http::assertNothingSent();
    }

    public function test_unreadable_phone_is_not_sent(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('99280-10', 'Oi', $empresa->id, $channel);

        $this->assertSame('invalid_phone', $result['error']);
        Http::assertNothingSent();
    }

    public function test_refusal_returns_its_code_and_is_logged(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response(['code' => 500, 'error' => 'no session', 'success' => false], 500)]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertFalse($result['success']);
        $this->assertSame('account_not_ready', $result['code']);
        $this->assertNull($result['retry_after']);
        $this->assertDatabaseHas('message_logs', ['empresa_id' => $empresa->id, 'status' => 'failed']);
    }

    public function test_server_down_returns_when_to_retry(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response('Service Unavailable', 503)]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertSame('server_unavailable', $result['code']);
        $this->assertSame(WhatsAppService::RETRY_AFTER_DEFAULT, $result['retry_after']);
        $this->assertFalse($result['ambiguous']);
    }

    public function test_a_gateway_error_after_sending_is_ambiguous_and_not_retried(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response('Bad Gateway', 502)]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertTrue($result['ambiguous']);
        $this->assertNull($result['retry_after']);
    }

    public function test_unreachable_api_is_retried_later(): void
    {
        $this->fakeWuzapi(['wuzapi.test/*' => Http::failedConnection()]);
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);

        $result = $this->service()->sendTextMessage('(47) 99280-1006', 'Oi', $empresa->id, $channel);

        $this->assertSame('connection_refused', $result['code']);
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
            'provider_account_id' => $accountId ??= 'acc_' . uniqid(),
            'provider_token'      => "token-{$accountId}",
            'nome'             => 'Vendas',
            'is_default'       => $isDefault,
            'ativo'            => true,
        ]);
    }
}
