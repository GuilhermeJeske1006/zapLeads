<?php

namespace Tests\Feature;

use App\Livewire\WhatsAppChannels;
use App\Models\Empresa;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\WuzapiProvider;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class WhatsAppChannelsTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Agenda Fácil', 'cidade' => 'Joinville', 'country' => 'BR']);
        $this->actingAs($user);
    }

    public function test_connect_creates_an_instance_with_its_own_token_and_signing_key_and_shows_the_qr_code(): void
    {
        $this->fakeLinking([$this->state(qr: 'data:image/png;base64,QR1')]);

        $screen = $this->screen()->call('abrirConexao')->set('nome', 'Vendas')->call('conectar');

        $channel = WhatsAppChannel::sole();
        $created = Http::recorded(fn (Request $request) => $request->url() === 'http://wuzapi.test/admin/users')->first()[0];
        $this->assertTrue($created->hasHeader('Authorization', 'admin-test-token'));
        $this->assertSame('https://zapleads.test/webhook/wuzapi', $created['webhook']);
        $this->assertSame(implode(',', WuzapiProvider::EVENTS), $created['events']);
        $this->assertSame([$created['token'], $created['hmacKey']], [$channel->provider_token, $channel->webhook_hmac_key]);
        $this->assertGreaterThanOrEqual(32, strlen($channel->webhook_hmac_key));
        $this->assertSame(['wuzapi', 'u1', 'qr_ready', true], [$channel->provider, $channel->provider_account_id, $channel->status, $channel->is_default]);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/connect'
            && $request->hasHeader('Token', $channel->provider_token)
            && $request['Subscribe'] === WuzapiProvider::EVENTS && $request['Immediate'] === true);

        $screen->assertSet('linkingId', $channel->id)
            ->assertSeeHtml('src="data:image/png;base64,QR1"')
            ->assertSeeHtml('wire:poll.3s="refreshLink"')
            ->assertDontSeeHtml($channel->provider_token)
            ->assertDontSeeHtml($channel->webhook_hmac_key);
    }

    public function test_new_channels_offer_only_the_three_current_roles(): void
    {
        foreach (['abrirConexao', 'abrirConexaoCloud'] as $form) {
            $this->screen()->call($form)
                ->assertSee(__('autonomy.channel_role_comercial'))
                ->assertSee(__('autonomy.channel_role_vendas'))
                ->assertSee(__('autonomy.channel_role_suporte'))
                ->assertDontSeeHtml('value="oficial"');
        }
    }

    public function test_manual_link_is_never_default_and_hides_bot_settings(): void
    {
        $this->fakeLinking([$this->state(qr: 'data:image/png;base64,QR1')]);

        $this->screen()->call('abrirConexao')->set('nome', 'Equipe')->set('funcao', 'suporte')
            ->assertDontSeeHtml('id="channel-agent"')->assertDontSeeHtml('id="channel-daily-limit"')
            ->assertDontSeeHtml('wire:model="isDefault"')
            ->set('isDefault', true)->set('agentId', 999)->set('assistenteNome', 'Bot')
            ->set('handoffWhatsapp', '123')->call('conectar')->assertHasNoErrors();

        $channel = WhatsAppChannel::sole();
        $this->assertSame(['suporte', false, null, null, null, 0], [
            $channel->funcao, $channel->is_default, $channel->agent_id, $channel->assistente_nome,
            $channel->handoff_whatsapp, $channel->limite_diario_prospeccao,
        ]);
    }

    public function test_cloud_manual_sales_and_edits_preserve_the_existing_default(): void
    {
        $default = $this->linkedChannel();
        Http::fake([
            'https://graph.facebook.com/v25.0/777*' => Http::response(['display_phone_number' => '+55 11 96666-5555']),
        ]);

        $screen = $this->screen()->call('abrirConexaoCloud')->set('nome', 'Equipe')->set('funcao', 'vendas')
            ->assertDontSeeHtml('id="cloud-agent"')->assertDontSeeHtml('id="cloud-limit"')
            ->set('cloudNumero', '+5511966665555')->set('cloudPhoneNumberId', '777')
            ->set('cloudAccessToken', 'EAA-good')->set('isDefault', true)->call('conectarCloud')->assertHasNoErrors();

        $channel = WhatsAppChannel::where('provider_account_id', '777')->sole();
        $this->assertSame('vendas', $channel->funcao);
        $screen->assertSee(__('messages.whatsapp_main_contact'));
        $screen->call('editar', $channel->id)->set('funcao', 'suporte')->set('isDefault', true)
            ->call('salvar')->assertHasNoErrors()->call('setDefault', $channel->id);
        $this->assertTrue($default->refresh()->is_default);
        $this->assertFalse($channel->refresh()->is_default);
        $this->assertSame('suporte', $channel->funcao);
    }

    public function test_manual_history_cannot_be_orphaned_or_switched_to_automatic(): void
    {
        $channel = $this->linkedChannel();
        $channel->update(['funcao' => 'vendas']);
        $channel->conversations()->create([
            'empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'channel_scope_id' => $channel->id,
        ]);

        $this->screen()->call('editar', $channel->id)->set('funcao', 'comercial')
            ->call('salvar')->assertHasErrors('funcao')
            ->call('remover', $channel->id)->assertSee(__('autonomy.manual_remove_history'));
        $this->assertSame('vendas', $channel->refresh()->funcao);
    }

    public function test_once_the_phone_links_the_number_the_panel_closes(): void
    {
        $this->fakeLinking([
            $this->state(qr: 'data:image/png;base64,QR1'),
            $this->state(connected: true, loggedIn: true, jid: '5547992801006:4@s.whatsapp.net'),
        ]);

        $this->screen()->set('nome', 'Vendas')->call('conectar')->call('refreshLink')
            ->assertSet('linkingId', null)->assertSet('qrCodeUrl', null)
            ->assertSee(__('messages.whatsapp_connect_done', ['numero' => '+5547992801006', 'canal' => 'Vendas']))
            ->assertDontSeeHtml('wire:poll');

        $channel = WhatsAppChannel::sole();
        $this->assertSame(['ready', '+5547992801006'], [$channel->status, $channel->numero]);
        $this->assertNotNull($channel->last_connected_at);
    }

    public function test_an_expired_qr_code_offers_a_new_one(): void
    {
        $this->fakeLinking([$this->state(qr: 'data:image/png;base64,QR1'), $this->state(), $this->state(qr: 'data:image/png;base64,QR2')]);
        $screen = $this->screen()->set('nome', 'Vendas')->call('conectar');
        WhatsAppChannel::query()->update(['disconnect_reason' => 'qr_timeout']); // the QRTimeout webhook

        $screen->call('refreshLink')
            ->assertSee(__('messages.whatsapp_connect_expired'))
            ->assertSee(__('messages.whatsapp_connect_new_qr'))
            ->assertDontSeeHtml('wire:poll');

        $screen->call('gerarNovoQr')->assertSet('qrCodeUrl', 'data:image/png;base64,QR2');
        $this->assertSame(2, Http::recorded(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/connect')->count());
    }

    public function test_a_pairing_code_links_without_scanning(): void
    {
        $this->fakeLinking([$this->state(connected: true, qr: 'data:image/png;base64,QR1')]);

        $screen = $this->screen()->set('nome', 'Vendas')->call('conectar')
            ->set('pairingPhone', '99280-10')->call('pedirCodigo')
            ->assertHasErrors('pairingPhone');

        $screen->set('pairingPhone', '(47) 99280-1006')->call('pedirCodigo')
            ->assertSet('pairingCode', 'WZYX-4K2Q')
            ->assertSee('WZYX-4K2Q')
            ->assertSee(__('messages.whatsapp_connect_code_expires'));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/pairphone' && $request['Phone'] === '5547992801006');
    }

    public function test_connecting_by_code_asks_for_it_once_the_session_is_up(): void
    {
        $this->fakeLinking([$this->state(), $this->state(connected: true, qr: 'data:image/png;base64,QR1')]);

        $screen = $this->screen()->set('nome', 'Vendas')->set('usePairingCode', true)->set('pairingPhone', '(47) 99280-1006')->call('conectar')
            ->assertSet('pairingPending', true)
            ->assertSee(__('messages.whatsapp_connect_code_wait'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/session/pairphone'));

        $screen->call('refreshLink')->assertSet('pairingCode', 'WZYX-4K2Q')->assertSet('pairingPending', false);
    }

    public function test_a_server_refusal_is_explained_and_nothing_is_created(): void
    {
        $this->fakeWuzapi(['wuzapi.test/admin/users' => Http::response(['code' => 401, 'error' => 'unauthorized', 'success' => false], 401)]);

        $this->screen()->set('nome', 'Vendas')->call('conectar')
            ->assertSee(__('messages.whatsapp_connect_failed', ['code' => 'unauthorized']));

        $this->assertDatabaseCount('whatsapp_channels', 0);
    }

    public function test_disconnect_and_reconnect_from_the_list(): void
    {
        $channel = $this->linkedChannel();
        $this->fakeWuzapi(['wuzapi.test/session/status' => Http::response($this->state(qr: 'data:image/png;base64,QR1'))]);

        $screen = $this->screen()->call('desconectar', $channel->id)->assertSee(__('messages.whatsapp_disconnected_done'));
        $this->assertSame(['disconnected', 'logged_out'], [$channel->fresh()->status, $channel->fresh()->disconnect_reason]);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/logout' && $request->hasHeader('Token', 'token-u1'));

        $screen->call('reconectar', $channel->id)
            ->assertSet('linkingId', $channel->id)
            ->assertSet('qrCodeUrl', 'data:image/png;base64,QR1');
    }

    public function test_remove_deletes_the_instance_on_wuzapi_first(): void
    {
        $channel = $this->linkedChannel();
        $gone = $this->linkedChannel('u-gone');
        $failing = $this->linkedChannel('u-fail');
        $this->fakeWuzapi([
            'wuzapi.test/admin/users/u-gone/full' => Http::response(['code' => 404, 'error' => 'user not found', 'success' => false], 404),
            'wuzapi.test/admin/users/u-fail/full' => Http::response(['code' => 500, 'error' => 'problem accessing DB', 'success' => false], 500),
        ]);

        $this->screen()
            ->call('remover', $channel->id)
            ->call('remover', $gone->id)
            ->call('remover', $failing->id)
            ->assertSee(__('messages.whatsapp_connect_failed', ['code' => 'request_failed']));

        $this->assertSame([$failing->id], WhatsAppChannel::pluck('id')->all());
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === 'http://wuzapi.test/admin/users/u1/full'
            && $request->hasHeader('Authorization', 'admin-test-token'));
    }

    public function test_edit_changes_name_limit_and_default(): void
    {
        $first = $this->linkedChannel();
        $second = $this->linkedChannel('u2', isDefault: false);

        $this->screen()->call('editar', $second->id)
            ->set('nome', 'Suporte')->set('limiteDiario', 10)->set('isDefault', true)
            ->call('salvar');

        $this->assertSame(['Suporte', 10, true], [$second->fresh()->nome, $second->fresh()->limite_diario_prospeccao, $second->fresh()->is_default]);
        $this->assertFalse($first->fresh()->is_default);
    }

    public function test_a_legacy_number_can_only_be_removed(): void
    {
        $legacy = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000009', 'ativo' => true]);
        $this->fakeWuzapi();

        $this->screen()
            ->assertSee(__('messages.whatsapp_legacy'))
            ->assertDontSee(__('messages.whatsapp_reconnect'))
            ->call('remover', $legacy->id);

        $this->assertDatabaseCount('whatsapp_channels', 0);
        Http::assertNothingSent();

        $this->expectException(ModelNotFoundException::class);
        $other = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000008', 'ativo' => true]);
        $this->screen()->call('reconectar', $other->id);
    }

    public function test_connect_accepts_agent_and_channel_handoff_whatsapp_and_rejects_invalid_values(): void
    {
        $this->fakeLinking([$this->state(qr: 'data:image/png;base64,QR1')]);
        $agentService = app(\App\Services\Agents\AgentService::class);
        $agent = $agentService->create($this->empresa, 'Atendente Padrão', ['instrucoes' => 'Atenda o cliente.']);
        $agentService->publish($agent);

        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $foreignAgent = $agentService->create($other, 'Agente Externo', ['instrucoes' => 'Externo.']);
        $agentService->publish($foreignAgent);

        $screen = $this->screen()->call('abrirConexao')
            ->assertSee('Atendente Padrão')
            ->set('nome', 'Atendente Ana')
            ->set('agentId', $foreignAgent->id)
            ->call('conectar')
            ->assertHasErrors('agentId')
            ->set('agentId', $agent->id)
            ->set('handoffWhatsapp', '123')
            ->call('conectar')
            ->assertHasErrors('handoffWhatsapp')
            ->set('handoffWhatsapp', '(47) 99280-1006')
            ->call('conectar')
            ->assertHasNoErrors();

        $channel = WhatsAppChannel::sole();
        $this->assertSame($agent->id, $channel->agent_id);
        $this->assertSame('+5547992801006', $channel->handoff_whatsapp);

        $screen->call('editar', $channel->id)
            ->assertSet('handoffWhatsapp', '+5547992801006')
            ->set('handoffWhatsapp', '')
            ->call('salvar')
            ->assertHasNoErrors();
        $this->assertNull($channel->fresh()->handoff_whatsapp);
    }

    public function test_channels_of_another_empresa_are_out_of_reach(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $foreign = WhatsAppChannel::create(['empresa_id' => $other->id, 'provider_account_id' => 'u-foreign', 'provider_token' => 'token-foreign', 'nome' => 'X', 'ativo' => true]);
        $this->fakeWuzapi();

        try {
            $this->screen()->call('desconectar', $foreign->id);
            $this->fail('Another empresa\'s channel must not be found');
        } catch (ModelNotFoundException) {
        }

        $this->expectException(ModelNotFoundException::class);
        try {
            $this->screen()->call('remover', $foreign->id);
        } finally {
            Http::assertNothingSent();
            $this->assertNotNull($foreign->fresh());
        }
    }

    private function screen()
    {
        return Livewire::test(WhatsAppChannels::class, ['empresaId' => $this->empresa->id]);
    }

    /**
     * WuzAPI creates instance "u1" and answers its /session/status with $states in turn (the last one repeats).
     *
     * @param list<array<string, mixed>> $states
     */
    private function fakeLinking(array $states): void
    {
        $sequence = Http::sequence();
        foreach ($states as $state) {
            $sequence->push($state);
        }
        $sequence->whenEmpty(Http::response(end($states)));

        $this->fakeWuzapi([
            'wuzapi.test/admin/users'       => Http::response(['code' => 201, 'success' => true, 'data' => ['id' => 'u1', 'name' => 'zapleads-e1-x']], 201),
            'wuzapi.test/session/status'    => $sequence,
            'wuzapi.test/session/pairphone' => Http::response(['code' => 200, 'success' => true, 'data' => ['LinkingCode' => 'WZYX-4K2Q']]),
        ]);
    }

    private function state(bool $connected = false, bool $loggedIn = false, string $qr = '', string $jid = ''): array
    {
        return ['code' => 200, 'success' => true, 'data' => [
            'id' => 'u1', 'connected' => $connected, 'loggedIn' => $loggedIn, 'qrcode' => $qr, 'jid' => $jid,
        ]];
    }

    private function linkedChannel(string $accountId = 'u1', bool $isDefault = true): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => $accountId, 'provider_token' => "token-{$accountId}",
            'status' => 'ready', 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => $isDefault, 'ativo' => true,
        ]);
    }
}
