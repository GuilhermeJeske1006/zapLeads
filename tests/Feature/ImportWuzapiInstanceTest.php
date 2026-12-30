<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use App\Models\WhatsAppChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImportWuzapiInstanceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        config(['services.wuzapi.user_token' => 'token-9']);
        $this->fakeWuzapi([
            'wuzapi.test/admin/users'     => Http::response(['code' => 200, 'success' => true, 'data' => [['id' => 9, 'name' => 'loja', 'token' => 'token-9']]]),
            'wuzapi.test/session/connect' => Http::response(['code' => 409, 'error' => 'already connected', 'success' => false], 409),
            'wuzapi.test/session/status'  => Http::response(['code' => 200, 'success' => true, 'data' => [
                'id' => '9', 'connected' => true, 'loggedIn' => true, 'qrcode' => '', 'jid' => '5547900000001:2@s.whatsapp.net',
            ]]),
        ]);
    }

    public function test_the_instance_of_the_env_token_becomes_a_linked_channel(): void
    {
        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id, '--nome' => 'Loja'])
            ->expectsOutputToContain('instance 9, status ready, +5547900000001')
            ->assertSuccessful();

        $channel = WhatsAppChannel::sole();
        $this->assertSame(['wuzapi', '9', 'token-9', 'Loja', 'ready', true], [
            $channel->provider, $channel->provider_account_id, $channel->provider_token, $channel->nome, $channel->status, $channel->is_default,
        ]);
        $this->assertGreaterThanOrEqual(32, strlen($channel->webhook_hmac_key));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/hmac/config'
            && $request->hasHeader('Token', 'token-9') && $request['hmac_key'] === $channel->webhook_hmac_key);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/webhook');
    }

    public function test_import_applies_the_manual_role_and_rejects_typos_before_connecting(): void
    {
        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id, '--funcao' => 'suport'])->assertFailed();
        Http::assertNothingSent();
        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id, '--funcao' => 'suporte'])->assertSuccessful();

        $channel = WhatsAppChannel::sole();
        $this->assertTrue($channel->isManual());
        $this->assertFalse($channel->is_default);
        $this->assertFalse($channel->mayProspect());
    }

    public function test_an_unknown_token_or_an_instance_already_imported_is_refused(): void
    {
        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id, '--token' => 'nope'])->assertFailed();
        $this->assertDatabaseCount('whatsapp_channels', 0);

        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id])->assertSuccessful();
        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id])
            ->expectsOutputToContain('already a channel')
            ->assertFailed();
        $this->assertDatabaseCount('whatsapp_channels', 1);
    }

    public function test_without_a_token_or_empresa_nothing_happens(): void
    {
        config(['services.wuzapi.user_token' => null]);

        $this->artisan('wuzapi:import', ['empresa' => $this->empresa->id])->assertFailed();
        $this->artisan('wuzapi:import', ['empresa' => 999, '--token' => 'token-9'])->assertFailed();
        Http::assertNothingSent();
    }
}
