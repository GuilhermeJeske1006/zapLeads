<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Prospecting\OutreachWriter;
use App\Services\WhatsApp\SenderIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SenderIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_of_selected_sender_overrides_manual_and_default_channel_names(): void
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Empresa', 'nome_vendedor' => 'Lucas']);
        $default = $this->channel($empresa, '1', 'Default seller', true);
        $selected = $this->channel($empresa, '2', 'Selected seller');
        $this->fakeWuzapi(['wuzapi.test/session/status' => Http::response(['success' => true, 'data' => ['pushName' => 'Rafael']])]);

        $this->assertSame('Rafael', OutreachWriter::empresaData($empresa, $selected)['nome_vendedor']);
        $this->assertSame('Rafael', $selected->fresh()->profile_name);
        $this->assertSame('Default seller', $default->fresh()->profile_name);
        OutreachWriter::empresaData($empresa, $selected);
        Http::assertSentCount(1);
    }

    public function test_failed_lookup_keeps_known_name_and_never_uses_another_companys_channel(): void
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Empresa', 'nome_vendedor' => 'Lucas']);
        $sender = $this->channel($empresa, '1', 'Mariana', true);
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Other']);
        $foreign = $this->channel($other, '2', 'Wrong seller');
        $this->fakeWuzapi(['wuzapi.test/session/status' => Http::response(['success' => false, 'error' => 'Unavailable'], 503)]);

        $identity = app(SenderIdentity::class);
        $this->assertSame('Mariana', $identity->name($empresa, $sender));
        $this->assertSame('Lucas', $identity->name($empresa, $foreign));
        Http::assertSentCount(1);
    }

    private function channel(Empresa $empresa, string $id, string $name, bool $default = false): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => $id, 'provider_token' => 'test-token-'.$id,
            'nome' => 'Internal label', 'profile_name' => $name, 'ativo' => true, 'is_default' => $default,
        ]);
    }
}
