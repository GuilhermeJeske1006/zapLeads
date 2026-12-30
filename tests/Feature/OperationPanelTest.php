<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_requires_a_connected_channel_after_configuring_the_profile(): void
    {
        [$empresa, , $owner] = $this->tenant();
        $empresa->update(['descricao_empresa' => 'Produtos para lojas', 'tipo_cliente_alvo' => 'Lojistas']);
        $channel = $this->channel($empresa);
        $channel->update(['status' => 'disconnected']);
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertSee('Conecte o WhatsApp');
        $channel->update(['status' => 'ready']);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Conecte o WhatsApp');
    }

    public function test_pause_forms_work_without_an_optional_reason(): void
    {
        [$empresa, $admin, $owner] = $this->tenant();
        foreach ([[$admin, 'admin.operations.kill-switch'], [$owner, 'tenant.operations.kill-switch']] as [$actor, $route]) {
            $payload = $actor->isMasterAdmin() ? ['empresa_id' => $empresa->id] : [];
            $this->actingAs($actor)->post(route($route), $payload + ['action' => 'halt'])->assertRedirect();
            $this->assertTrue((bool) $empresa->fresh()->quota?->kill_switch_active);
            $this->post(route($route), $payload + ['action' => 'resume'])->assertRedirect();
            $this->assertFalse((bool) $empresa->fresh()->quota?->kill_switch_active);
        }
    }

    private function tenant(): array
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $operator = User::factory()->create(['onboarding_completed_at' => now()]);
        $operator->forceFill(['is_master_admin' => true])->save();
        $empresa = Empresa::create(['user_id' => $owner->id, 'nome' => 'Projeto ' . $owner->id, 'bot_ativo' => false]);

        return [$empresa, $operator, $owner];
    }

    private function channel(Empresa $empresa): WhatsAppChannel
    {
        return $empresa->whatsappChannels()->create([
            'provider' => 'wuzapi', 'provider_account_id' => Str::uuid(), 'provider_token' => 'fake',
            'nome' => 'Canal de teste', 'status' => 'ready', 'ativo' => true,
        ]);
    }

    private function conversation(Empresa $empresa, WhatsAppChannel $channel, string $phone): Conversation
    {
        return Conversation::create([
            'empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id,
            'telefone' => $phone, 'status' => 'active',
        ]);
    }

    private function delivered(Conversation $conversation, AgentVersion $version): void
    {
        $inbound = Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => 'Olá', 'type' => 'text',
        ]);
        AgentRun::create([
            'empresa_id' => $conversation->empresa_id, 'agent_id' => $version->agent_id,
            'agent_version_id' => $version->id, 'conversation_id' => $conversation->id,
            'message_id' => $inbound->id, 'correlation_id' => (string) Str::uuid(), 'status' => AgentRun::SUCCEEDED,
        ]);
        Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Olá!', 'type' => 'text',
            'status' => 'delivered', 'ai_generated' => true, 'automation_purpose' => 'reply', 'reply_to_message_id' => $inbound->id,
        ]);
    }
}
