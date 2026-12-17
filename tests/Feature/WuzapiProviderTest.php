<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuzapiException;
use App\Services\WhatsApp\WuzapiProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class WuzapiProviderTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $this->channel = WhatsAppChannel::create(['empresa_id' => $empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7', 'nome' => 'Vendas', 'ativo' => true]);
    }

    public function test_container_gives_the_wuzapi_provider(): void
    {
        $this->assertInstanceOf(WuzapiProvider::class, app(WhatsAppProvider::class));
    }

    public function test_text_goes_with_the_instance_token_and_our_message_id(): void
    {
        $this->fakeWuzapi();

        $sent = $this->provider()->sendText($this->channel, '+5547992801006', 'Oi!', '3EB0ABC');

        $this->assertSame(['id' => '3EB0ABC', 'status' => 'sent'], $sent);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'http://wuzapi.test/chat/send/text'
            && $request->hasHeader('Token', 'token-7')
            && !$request->hasHeader('Authorization')
            && $request->data() === ['Phone' => '5547992801006', 'Body' => 'Oi!', 'Id' => '3EB0ABC']);
    }

    public function test_image_goes_by_url_and_only_images_are_supported(): void
    {
        $this->fakeWuzapi();

        $this->provider()->sendMedia($this->channel, 'lid:201843727138927', 'image', 'https://example.com/a.jpg', null, '3EB0IMG');

        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/chat/send/image'
            && $request->data() === ['Phone' => '201843727138927@lid', 'Image' => 'https://example.com/a.jpg', 'Id' => '3EB0IMG']);

        $this->expectException(InvalidArgumentException::class);
        $this->provider()->sendMedia($this->channel, '+5547992801006', 'video', 'https://example.com/a.mp4', null, '3EB0VID');
    }

    public function test_refusals_are_read_into_codes(): void
    {
        $cases = [
            [Http::response(['code' => 500, 'error' => 'no session', 'success' => false], 500), 'account_not_ready', false],
            [Http::response(['code' => 401, 'error' => 'unauthorized', 'success' => false], 401), 'unauthorized', false],
            [Http::response('Bad Gateway', 502), 'server_unavailable', true],
            [Http::response(['code' => 400, 'error' => 'missing Body in Payload', 'success' => false], 400), 'request_failed', false],
        ];

        foreach ($cases as [$response, $code, $transient]) {
            $this->fakeWuzapi(['wuzapi.test/chat/send/text' => $response]);
            try {
                $this->provider()->sendText($this->channel, '+5547992801006', 'Oi!', '3EB0X');
                $this->fail("Expected {$code}");
            } catch (WuzapiException $e) {
                $this->assertSame([$code, $transient], [$e->errorCode, $e->isTransient()]);
            }
        }

        Http::assertSentCount(1); // refusals are not retried here
    }

    public function test_connection_errors_are_retried_then_reported(): void
    {
        $this->fakeWuzapi(['wuzapi.test/*' => Http::failedConnection()]);

        try {
            $this->provider()->getAccount($this->channel);
            $this->fail('Expected a WuzapiException');
        } catch (WuzapiException $e) {
            $this->assertSame('connection_refused', $e->errorCode);
            $this->assertTrue($e->isTransient());
            $this->assertFalse($e->isAmbiguous());
        }
    }

    public function test_a_read_timeout_is_not_repeated_and_is_ambiguous(): void
    {
        $this->fakeWuzapi(['wuzapi.test/*' => Http::failedConnection('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received')]);

        try {
            $this->provider()->getAccount($this->channel);
            $this->fail('Expected a WuzapiException');
        } catch (WuzapiException $e) {
            $this->assertSame('connection_failed', $e->errorCode);
            $this->assertTrue($e->isAmbiguous());
        }
        Http::assertSentCount(1);
    }

    public function test_without_server_or_admin_token_nothing_is_called(): void
    {
        $this->fakeWuzapi();
        config(['services.wuzapi.admin_token' => null]);

        try {
            $this->provider()->createAccount('x', 'token', str_repeat('k', 32));
            $this->fail('Expected a WuzapiException');
        } catch (WuzapiException $e) {
            $this->assertSame('not_configured', $e->errorCode);
        }

        config(['services.wuzapi.base_url' => null]);
        try {
            $this->provider()->getAccount($this->channel);
            $this->fail('Expected a WuzapiException');
        } catch (WuzapiException $e) {
            $this->assertSame('not_configured', $e->errorCode);
        }

        Http::assertNothingSent();
    }

    public function test_connect_tolerates_a_session_already_running(): void
    {
        $this->fakeWuzapi(['wuzapi.test/session/connect' => Http::response(['code' => 409, 'error' => 'already connected', 'success' => false], 409)]);

        $this->provider()->connect($this->channel);

        Http::assertSent(fn (Request $request) => $request['Subscribe'] === WuzapiProvider::EVENTS && $request['Immediate'] === true);
    }

    public function test_connect_sets_the_webhook_key_again_before_the_session_starts(): void
    {
        $this->channel->update(['webhook_hmac_key' => str_repeat('k', 64)]);
        $this->fakeWuzapi();

        $this->provider()->connect($this->channel);

        $this->assertSame(
            ['http://wuzapi.test/session/hmac/config', 'http://wuzapi.test/session/connect'],
            Http::recorded()->map(fn (array $pair) => $pair[0]->url())->all(),
        );
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/hmac/config'
            && $request->hasHeader('Token', 'token-7')
            && $request['hmac_key'] === str_repeat('k', 64));
    }

    public function test_status_is_read_into_link_state(): void
    {
        $this->fakeWuzapi(['wuzapi.test/session/status' => Http::response(['code' => 200, 'success' => true, 'data' => [
            'id' => '7', 'connected' => true, 'loggedIn' => true, 'qrcode' => '', 'jid' => '554792801006:12@s.whatsapp.net',
        ]])]);

        $this->assertSame(
            ['connected' => true, 'loggedIn' => true, 'qrCodeUrl' => null, 'phone' => '+5547992801006'],
            $this->provider()->getAccount($this->channel),
        );
    }

    public function test_sender_profile_uses_own_push_name_and_never_instance_or_contact_labels(): void
    {
        $this->fakeWuzapi([
            'wuzapi.test/session/status' => Http::response(['success' => true, 'data' => [
                'loggedIn' => true, 'jid' => '554792801006:12@s.whatsapp.net', 'name' => 'zapleads-instance',
            ]]),
            'wuzapi.test/user/contacts' => Http::response(['success' => true, 'data' => [
                '554792801006@s.whatsapp.net' => ['PushName' => '  Rafael  ', 'FullName' => 'Saved label'],
                '5547900000002@s.whatsapp.net' => ['PushName' => 'Recipient'],
            ]]),
        ]);

        $this->assertSame('Rafael', $this->provider()->getProfileName($this->channel));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/user/contacts'
            && $request->hasHeader('Token', 'token-7'));
    }

    public function test_missing_own_profile_does_not_use_another_contact_or_instance_name(): void
    {
        $this->fakeWuzapi([
            'wuzapi.test/session/status' => Http::response(['success' => true, 'data' => [
                'loggedIn' => true, 'jid' => '5547900000001@s.whatsapp.net', 'name' => 'Wrong name',
            ]]),
            'wuzapi.test/user/contacts' => Http::response(['success' => true, 'data' => [
                '5547900000002@s.whatsapp.net' => ['PushName' => 'Recipient'],
            ]]),
        ]);

        $this->assertNull($this->provider()->getProfileName($this->channel));
    }

    public function test_check_numbers_takes_at_most_fifty(): void
    {
        $this->fakeWuzapi(['wuzapi.test/user/check' => Http::response(['code' => 200, 'success' => true, 'data' => ['Users' => [
            ['IsInWhatsapp' => true, 'JID' => '5547992801006@s.whatsapp.net', 'Query' => '5547992801006', 'VerifiedName' => 'Studio Bella'],
            ['IsInWhatsapp' => false, 'JID' => '', 'Query' => '5547911112222', 'VerifiedName' => ''],
        ]]])]);

        $this->assertSame([], $this->provider()->checkNumbers($this->channel, []));
        $this->assertSame([
            ['phone' => '+5547992801006', 'onWhatsApp' => true, 'contactId' => '5547992801006@s.whatsapp.net', 'businessName' => 'Studio Bella'],
            ['phone' => '+5547911112222', 'onWhatsApp' => false, 'contactId' => null, 'businessName' => null],
        ], $this->provider()->checkNumbers($this->channel, ['+5547992801006', '+5547911112222']));
        Http::assertSent(fn (Request $request) => $request['Phone'] === ['5547992801006', '5547911112222']);

        $this->expectException(InvalidArgumentException::class);
        $this->provider()->checkNumbers($this->channel, array_fill(0, 51, '+5547992801006'));
    }

    public function test_an_instance_is_found_by_its_token_and_its_webhook_pointed_here(): void
    {
        $this->fakeWuzapi(['wuzapi.test/admin/users' => Http::response(['code' => 200, 'success' => true, 'data' => [
            ['id' => '3', 'name' => 'outro', 'token' => 'token-3'],
            ['id' => '9', 'name' => 'loja', 'token' => 'token-9', 'jid' => '5547900000001:2@s.whatsapp.net'],
        ]])]);

        $this->assertSame('9', $this->provider()->findAccountByToken('token-9')['id']);
        $this->assertNull($this->provider()->findAccountByToken('nope'));

        $this->provider()->configureWebhook($this->channel, str_repeat('k', 40));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/webhook'
            && $request['webhookurl'] === 'https://zapleads.test/webhook/wuzapi' && $request['events'] === WuzapiProvider::EVENTS);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/hmac/config' && $request['hmac_key'] === str_repeat('k', 40));
    }

    private function provider(): WuzapiProvider
    {
        return app(WhatsAppProvider::class);
    }
}
