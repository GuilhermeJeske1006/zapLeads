<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppTemplate;
use App\Services\LeadMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Catalog follow-ups and lead_capture sequences go through the empresa's linked number, free text anytime. */
class LeadMessengerTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private WhatsAppChannel $channel;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Doce Lar']);
        $this->channel = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider_account_id' => 'acc_loja', 'provider_token' => 'test-token', 'nome' => 'Loja', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true]);
        $this->lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Carla', 'telefone' => '(47) 99280-1006', 'source' => 'internal']);
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, $this->lead->telefone_e164, 'written_request', 'Autorização explícita do contato fictício.');
    }

    public function test_inside_the_session_free_text_goes_and_shows_in_the_chat(): void
    {
        $this->conversation(lastInbound: now()->subHours(2));

        $outcome = $this->messenger()->send($this->lead, 'Oi Carla! Posso ajudar?', 'https://loja.test/storage/bolo.jpg');

        $this->assertSame(LeadMessenger::SENT, $outcome);
        $message = Message::sole();
        $this->assertSame(['Oi Carla! Posso ajudar?', 'image', 'https://loja.test/storage/bolo.jpg', null], [$message->message, $message->type, $message->media_url, $message->content_sid]);
        $this->assertSame('Oi Carla! Posso ajudar?', $message->conversation->last_message);
        Queue::assertPushed(SendWhatsAppMessageJob::class);
    }

    public function test_a_linked_number_sends_free_text_days_after_the_last_message_even_with_templates(): void
    {
        $this->template('sem_nome', ['1' => 'mensagem_sem_saudacao'], 'Olá! {{1}}');
        $this->conversation(lastInbound: now()->subDays(3));

        $outcome = $this->messenger()->send($this->lead, 'Oi Carla! Viu o catálogo?', 'https://loja.test/storage/bolo.jpg');

        $this->assertSame(LeadMessenger::SENT, $outcome);
        $message = Message::sole();
        $this->assertSame(['Oi Carla! Viu o catálogo?', 'image', 'https://loja.test/storage/bolo.jpg'], [$message->message, $message->type, $message->media_url]);
        $this->assertFalse($message->isTemplate());
        Queue::assertPushed(SendWhatsAppMessageJob::class);
    }

    public function test_a_conversation_on_a_legacy_twilio_number_moves_to_the_linked_channel(): void
    {
        $legacy = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000009', 'ativo' => true]);
        $this->conversation(lastInbound: now()->subDays(3))->update(['whatsapp_channel_id' => $legacy->id]);

        $this->assertSame(LeadMessenger::SENT, $this->messenger()->send($this->lead, 'Oi!'));

        $this->assertSame($this->channel->id, Message::sole()->conversation->whatsapp_channel_id);
    }

    public function test_opted_out_blocked_or_unreachable_leads_get_nothing(): void
    {
        $this->conversation(lastInbound: now(), status: 'blocked');
        $this->assertSame(LeadMessenger::OPTED_OUT, $this->messenger()->send($this->lead, 'Oi!'));

        $other = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Sem DDD', 'telefone' => '9280-1006']);
        $this->assertSame(LeadMessenger::INVALID_PHONE, $this->messenger()->send($other, 'Oi!'));

        $this->channel->update(['ativo' => false]);
        $third = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Ana', 'telefone' => '(47) 99111-2222']);
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, $third->telefone_e164, 'written_request', 'Autorização explícita do destinatário fictício.');
        $this->assertSame(LeadMessenger::NO_CHANNEL, $this->messenger()->send($third, 'Oi!'));

        $this->assertDatabaseCount('messages', 0);
    }

    private function messenger(): LeadMessenger
    {
        return app(LeadMessenger::class);
    }

    private function conversation($lastInbound, string $status = 'active'): Conversation
    {
        return Conversation::create([
            'empresa_id'          => $this->empresa->id,
            'telefone'            => '+5547992801006',
            'lead_id'             => $this->lead->id,
            'whatsapp_channel_id' => $this->channel->id,
            'status'              => $status,
            'last_inbound_at'     => $lastInbound,
            'last_message_at'     => $lastInbound,
        ]);
    }

    private function template(string $nome, array $variaveis, string $corpo = 'Olá, {{1}}! {{2}}'): WhatsAppTemplate
    {
        return WhatsAppTemplate::create([
            'empresa_id'    => $this->empresa->id,
            'nome'          => $nome,
            'content_sid'   => 'HX' . str_pad((string) WhatsAppTemplate::count(), 32, 'a'),
            'corpo_preview' => $corpo,
            'variaveis'     => $variaveis,
            'status'        => 'approved',
        ]);
    }
}
