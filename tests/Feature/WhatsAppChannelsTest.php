<?php

namespace Tests\Feature;

use App\Livewire\WhatsAppChannels;
use App\Models\Empresa;
use App\Models\User;
use App\Models\WhatsAppChannel;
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
        $this->empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Agenda Fácil', 'cidade' => 'Joinville - SC', 'country' => 'BR']);
        $this->actingAs($user);
    }

    public function test_connect_creates_the_account_in_the_empresa_city_and_shows_the_qr_code(): void
    {
        $this->fakeLinking([$this->account()]);

        $component = $this->screen()
            ->call('abrirConexao')
            ->set('nome', 'Vendas')
            ->call('conectar');

        $channel = WhatsAppChannel::sole();
        $this->assertSame(['wuapi', 'acc_new', 'qr_ready', null, true], [$channel->provider, $channel->wuapi_account_id, $channel->status, $channel->numero, $channel->is_default]);
        $component->assertSet('linkingId', $channel->id)
            ->assertSet('qrCodeUrl', 'data:image/png;base64,QR1')
            ->assertSeeHtml('src="data:image/png;base64,QR1"')
            ->assertSeeHtml('wire:poll.3s="refreshLink"');
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), '/v1/proxy-locations')
            && $request['q'] === 'Joinville' && $request['country'] === 'BR');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === 'https://api.wuapi.dev/v1/accounts'
            && $request->data() === ['name' => 'Vendas', 'proxyLocation' => ['country' => 'BR', 'city' => 'joinville']]);
    }

    public function test_a_city_without_proxy_falls_back_to_its_country(): void
    {
        $this->empresa->update(['cidade' => 'Pomerode']);
        $this->fakeLinking([$this->account()], locations: fn (Request $request) => Http::response(['object' => 'list', 'nextCursor' => null, 'items' => ($request->data()['q'] ?? null)
            ? [['object' => 'proxy_location', 'country' => 'BR', 'countryName' => 'Brazil', 'city' => 'pomerania', 'cityName' => 'Pomerânia']]
            : [['object' => 'proxy_location', 'country' => 'BR', 'countryName' => 'Brazil', 'city' => 'sãopaulo', 'cityName' => 'São Paulo']],
        ]));

        $this->screen()->set('nome', 'Vendas')->call('conectar');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.wuapi.dev/v1/accounts'
            && $request['proxyLocation'] === ['country' => 'BR', 'city' => 'sãopaulo']);
    }

    public function test_once_the_phone_links_the_number_the_panel_closes_and_pacing_is_set(): void
    {
        $this->fakeLinking([
            $this->account(),
            $this->account(['status' => 'ready', 'qrCodeUrl' => null, 'phone' => '+5547992801006', 'lastConnectedAt' => '2026-10-01T12:00:00.000Z', 'updatedAt' => '2026-10-01T12:00:05.000Z']),
        ]);

        $component = $this->screen()->set('nome', 'Vendas')->call('conectar')->call('refreshLink');

        $component->assertSet('linkingId', null)->assertSet('qrCodeUrl', null)
            ->assertSee(__('messages.whatsapp_connect_done', ['numero' => '+5547992801006', 'canal' => 'Vendas']))
            ->assertDontSeeHtml('wire:poll');
        $this->assertSame(['ready', '+5547992801006'], [WhatsAppChannel::sole()->status, WhatsAppChannel::sole()->numero]);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->data() === ['pacing' => ['messagesPerMinute' => 12, 'firstContactPerMinute' => 5, 'typing' => ['enabled' => true]]]);
    }

    public function test_an_expired_qr_code_offers_a_new_one(): void
    {
        $this->fakeLinking([
            $this->account(['status' => 'disconnected', 'qrCodeUrl' => null, 'disconnectReason' => 'link_timeout']),
            $this->account(['qrCodeUrl' => 'data:image/png;base64,QR2', 'updatedAt' => '2026-10-01T12:20:00.000Z']),
        ]);

        $component = $this->screen()->set('nome', 'Vendas')->call('conectar')
            ->assertSee(__('messages.whatsapp_connect_expired'))
            ->assertSee(__('messages.whatsapp_connect_new_qr'))
            ->assertDontSeeHtml('wire:poll');

        $component->call('gerarNovoQr')->assertSet('qrCodeUrl', 'data:image/png;base64,QR2');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/accounts/acc_new/reconnect'));
    }

    public function test_a_pairing_code_links_without_scanning(): void
    {
        $this->fakeLinking([$this->account()], extra: [
            'api.wuapi.dev/v1/accounts/acc_new/pairing-code' => Http::response(['object' => 'pairing_code', 'accountId' => 'acc_new', 'code' => 'WZYX-4K2Q', 'expiresAt' => '2026-10-01T15:04:51.000Z'], 201),
        ]);

        $component = $this->screen()->set('nome', 'Vendas')->call('conectar')
            ->set('pairingPhone', '99280-10')->call('pedirCodigo')
            ->assertHasErrors('pairingPhone');

        $component->set('pairingPhone', '(47) 99280-1006')->call('pedirCodigo')
            ->assertSet('pairingCode', 'WZYX-4K2Q')
            ->assertSee('WZYX-4K2Q')
            ->assertSee(__('messages.whatsapp_connect_code_expires', ['time' => '12:04'])); // São Paulo
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/pairing-code') && $request['phone'] === '+5547992801006');
    }

    public function test_connecting_by_code_from_the_start_sends_the_phone(): void
    {
        $this->fakeLinking([$this->account(['qrCodeUrl' => null, 'pairingCode' => 'ABCD-1234'])]);

        $this->screen()->set('nome', 'Vendas')->set('usePairingCode', true)->set('pairingPhone', '(47) 99280-1006')->call('conectar')
            ->assertSet('pairingCode', 'ABCD-1234');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.wuapi.dev/v1/accounts' && $request['pairingPhone'] === '+5547992801006');
    }

    public function test_plan_limit_is_explained_and_nothing_is_created(): void
    {
        $this->fakeLinking([], extra: [
            'api.wuapi.dev/v1/accounts' => Http::response(['code' => 'upgrade_required', 'message' => 'Upgrade.'], 402),
        ]);

        $this->screen()->set('nome', 'Vendas')->call('conectar')
            ->assertSee(__('messages.whatsapp_connect_plan_limit'));

        $this->assertDatabaseCount('whatsapp_channels', 0);
    }

    public function test_disconnect_and_reconnect_from_the_list(): void
    {
        $channel = $this->linkedChannel();
        $this->fakeWuapi([
            'api.wuapi.dev/v1/accounts/acc_1/logout'    => Http::response($this->account(['id' => 'acc_1', 'status' => 'ready', 'phone' => '+5547900000001'])),
            'api.wuapi.dev/v1/accounts/acc_1/reconnect' => Http::response($this->account(['id' => 'acc_1', 'status' => 'initializing', 'qrCodeUrl' => null])),
            'api.wuapi.dev/v1/accounts/acc_1'           => Http::response($this->account(['id' => 'acc_1'])),
        ]);

        $component = $this->screen()->call('desconectar', $channel->id)
            ->assertSee(__('messages.whatsapp_disconnected_done'));
        $this->assertSame(['disconnected', 'logged_out'], [$channel->fresh()->status, $channel->fresh()->disconnect_reason]);

        $component->call('reconectar', $channel->id)
            ->assertSet('linkingId', $channel->id)
            ->assertSet('qrCodeUrl', 'data:image/png;base64,QR1');
    }

    public function test_remove_deletes_the_account_on_wuapi_first(): void
    {
        $channel = $this->linkedChannel();
        $gone = $this->linkedChannel('acc_gone');
        $failing = $this->linkedChannel('acc_fail');
        $this->fakeWuapi([
            'api.wuapi.dev/v1/accounts/acc_gone' => Http::response(['code' => 'not_found', 'message' => 'No such account.'], 404),
            'api.wuapi.dev/v1/accounts/acc_fail' => Http::response(['code' => 'internal_error', 'message' => 'Oops.'], 500),
            'api.wuapi.dev/v1/accounts/acc_1'    => Http::response(null, 204),
        ]);

        $this->screen()
            ->call('remover', $channel->id)
            ->call('remover', $gone->id)
            ->call('remover', $failing->id)
            ->assertSee(__('messages.whatsapp_connect_failed', ['code' => 'internal_error']));

        $this->assertSame([$failing->id], WhatsAppChannel::pluck('id')->all());
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/v1/accounts/acc_1'));
    }

    public function test_edit_changes_name_limit_and_default(): void
    {
        $first = $this->linkedChannel();
        $second = $this->linkedChannel('acc_2', isDefault: false);

        $this->screen()->call('editar', $second->id)
            ->set('nome', 'Suporte')->set('limiteDiario', 10)->set('isDefault', true)
            ->call('salvar');

        $this->assertSame(['Suporte', 10, true], [$second->fresh()->nome, $second->fresh()->limite_diario_prospeccao, $second->fresh()->is_default]);
        $this->assertFalse($first->fresh()->is_default);
    }

    public function test_a_legacy_twilio_number_can_only_be_removed(): void
    {
        $legacy = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000009', 'ativo' => true]);
        $this->fakeWuapi();

        $this->screen()
            ->assertSee(__('messages.whatsapp_legacy_twilio'))
            ->assertDontSee(__('messages.whatsapp_reconnect'))
            ->call('remover', $legacy->id);

        $this->assertDatabaseCount('whatsapp_channels', 0);
        Http::assertNothingSent();

        $this->expectException(ModelNotFoundException::class);
        $other = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000008', 'ativo' => true]);
        $this->screen()->call('reconectar', $other->id);
    }

    public function test_channels_of_another_empresa_are_out_of_reach(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $foreign = WhatsAppChannel::create(['empresa_id' => $other->id, 'wuapi_account_id' => 'acc_foreign', 'nome' => 'X', 'ativo' => true]);
        $this->fakeWuapi();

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
     * wuapi creates "acc_new" and answers its GETs with $accounts in turn (the last one repeats).
     *
     * @param list<array<string, mixed>> $accounts
     * @param array<string, mixed> $extra stubs matched first
     */
    private function fakeLinking(array $accounts, ?\Closure $locations = null, array $extra = []): void
    {
        $sequence = Http::sequence();
        foreach ($accounts as $account) {
            $sequence->push($account);
        }
        if ($accounts !== []) {
            $sequence->whenEmpty(Http::response(end($accounts)));
        }

        $this->fakeWuapi($extra + [
            'api.wuapi.dev/v1/proxy-locations*'          => $locations ?? Http::response(['object' => 'list', 'nextCursor' => null, 'items' => [
                ['object' => 'proxy_location', 'country' => 'BR', 'countryName' => 'Brazil', 'city' => 'joinville', 'cityName' => 'Joinville'],
            ]]),
            'api.wuapi.dev/v1/accounts/acc_new/reconnect' => Http::response($this->account(['status' => 'initializing', 'qrCodeUrl' => null])),
            'api.wuapi.dev/v1/accounts/acc_new'           => $sequence,
            'api.wuapi.dev/v1/accounts'                   => Http::response(['object' => 'account', 'id' => 'acc_new', 'status' => 'initializing'], 201),
        ]);
    }

    private function account(array $overrides = []): array
    {
        return array_merge([
            'object' => 'account', 'id' => 'acc_new', 'name' => 'Vendas', 'status' => 'qr_ready', 'reconnecting' => false,
            'phone' => null, 'qrCodeUrl' => 'data:image/png;base64,QR1', 'pairingCode' => null, 'pairingCodeExpiresAt' => null,
            'disconnectReason' => null, 'pacing' => ['messagesPerMinute' => 0, 'firstContactPerMinute' => 0, 'custom' => false],
            'lastConnectedAt' => null, 'updatedAt' => '2026-10-01T12:00:00.000Z',
        ], $overrides);
    }

    private function linkedChannel(string $accountId = 'acc_1', bool $isDefault = true): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'wuapi_account_id' => $accountId, 'status' => 'ready', 'nome' => 'Vendas',
            'numero' => '+5547900000001', 'is_default' => $isDefault, 'ativo' => true,
        ]);
    }
}
