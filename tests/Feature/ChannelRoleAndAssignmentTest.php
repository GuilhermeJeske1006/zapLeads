<?php

namespace Tests\Feature;

use App\Jobs\SendOutreachDraftJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Autopilot\AutopilotService;
use App\Services\Prospecting\ContactPermissionService;
use App\Services\Prospecting\LeadAssignmentService;
use App\Services\Prospecting\OutboundMessagePolicy;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Official number never prospects; one commercial number owns each lead (validation items 1, 2, 9). */
class ChannelRoleAndAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi']);
    }

    public function test_official_channel_has_no_prospecting_capacity_in_the_database(): void
    {
        $official = $this->channel('oficial', limit: 50);

        $this->assertSame(0, $official->fresh()->limite_diario_prospeccao);
        $this->assertTrue($official->isOfficial());
        $this->assertFalse($official->mayProspect());
        $this->assertSame(0, $this->empresa->whatsappChannels()->prospecting()->count());
    }

    public function test_official_connected_and_commercial_down_sends_zero_prospecting(): void
    {
        $this->channel('oficial');
        $commercial = $this->channel('comercial');
        $commercial->update(['ativo' => false]);
        $lead = $this->lead('+55 47 99280-1006');

        $this->assertContains('canal', app(AutopilotService::class)->blockers($this->empresa->fresh()));

        $draft = $this->draft($lead);
        $this->assertRefused('no_channel', fn () => app(OutreachService::class)->approve($draft));
        $this->assertNull($lead->fresh()->canal_responsavel_id);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_a_lead_talking_to_the_official_number_is_not_prospected_from_it(): void
    {
        $official = $this->channel('oficial');
        $this->channel('comercial');
        $lead = $this->lead('+55 47 99280-1006');
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => $lead->telefone, 'whatsapp_channel_id' => $official->id]);

        $this->assertRefused('official_channel', fn () => app(OutreachService::class)->approve($this->draft($lead)));
    }

    public function test_policy_blocks_a_queued_prospecting_message_on_the_official_number(): void
    {
        $official = $this->channel('oficial');
        $lead = $this->lead('+55 47 99280-1006');
        $conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => $lead->telefone, 'lead_id' => $lead->id, 'whatsapp_channel_id' => $official->id]);
        $draft = OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'texto_final' => 'Oi']);
        $message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text',
            'status' => 'sending', 'outreach_draft_id' => $draft->id, 'automation_purpose' => 'prospecting']);

        $this->assertSame('official_channel', app(OutboundMessagePolicy::class)->reason($message, $this->empresa->id, $lead->telefone_e164));
    }

    public function test_first_approval_makes_the_chosen_number_responsible_and_it_sticks(): void
    {
        $a = $this->channel('comercial');
        $b = $this->channel('comercial');
        $lead = $this->lead('+55 47 99280-1006');

        $draft = app(OutreachService::class)->approve($this->draft($lead));
        $owner = $lead->fresh()->canal_responsavel_id;

        $this->assertContains($owner, [$a->id, $b->id]);
        $this->assertSame($owner, $draft->whatsapp_channel_id);
        $this->assertDatabaseHas('lead_assignments', ['lead_id' => $lead->id, 'whatsapp_channel_id' => $owner, 'motivo' => LeadAssignment::INICIAL]);

        // The responsible number goes down: the lead waits for it instead of moving to the other one.
        WhatsAppChannel::whereKey($owner)->update(['ativo' => false]);
        $next = $this->draft($lead, etapa: 1);
        $this->assertRefused('channel_unavailable', fn () => app(OutreachService::class)->approve($next));
        $this->assertSame($owner, $lead->fresh()->canal_responsavel_id);
    }

    public function test_concurrent_claims_end_with_one_responsible(): void
    {
        $a = $this->channel('comercial');
        $b = $this->channel('comercial');
        $lead = $this->lead('+55 47 99280-1006');
        $service = app(LeadAssignmentService::class);

        // Two workers read the lead without an owner and both try to claim it.
        $staleA = Lead::find($lead->id);
        $staleB = Lead::find($lead->id);
        $first = $service->claim($staleA, $a);
        $second = $service->claim($staleB, $b);

        $this->assertSame($a->id, $first->id);
        $this->assertSame($a->id, $second->id);
        $this->assertSame(1, LeadAssignment::where('lead_id', $lead->id)->count());
    }

    public function test_the_database_holds_one_queued_first_message_per_number(): void
    {
        $lead = $this->lead('+55 47 99280-1006');
        $twin = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Mesma pessoa', 'telefone' => '47 99280 1006']);
        $this->draft($lead);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->draft($twin);
    }

    public function test_sending_frees_the_key_for_a_later_reapproach(): void
    {
        $lead = $this->lead('+55 47 99280-1006');
        $draft = $this->draft($lead);
        $this->assertNotNull($draft->primeiro_contato_chave);

        $draft->update(['status' => 'sent']);

        $this->assertNull($draft->fresh()->primeiro_contato_chave);
    }

    public function test_a_scheduled_draft_waits_while_the_responsible_number_is_down(): void
    {
        $channel = $this->channel('comercial');
        $lead = $this->lead('+55 47 99280-1006');
        $draft = app(OutreachService::class)->approve($this->draft($lead));
        $channel->update(['ativo' => false]);
        Queue::fake();

        $draft->update(['scheduled_for' => now()->subMinute()]);
        (new SendOutreachDraftJob($draft->id))->handle(app(OutreachService::class));

        $this->assertSame(['approved', 'channel_unavailable'], [$draft->fresh()->status, $draft->fresh()->erro]);
        Queue::assertPushed(SendOutreachDraftJob::class);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_transfer_is_recorded_and_refuses_the_official_number(): void
    {
        $a = $this->channel('comercial');
        $b = $this->channel('comercial');
        $official = $this->channel('oficial');
        $lead = $this->lead('+55 47 99280-1006');
        $service = app(LeadAssignmentService::class);
        $service->claim($lead, $a);

        $service->transfer($lead, $b, $this->empresa->user_id);
        $this->assertSame($b->id, $lead->fresh()->canal_responsavel_id);
        $this->assertNotNull(LeadAssignment::where('lead_id', $lead->id)->where('whatsapp_channel_id', $a->id)->value('encerrado_em'));

        $this->assertRefused('official_channel', fn () => $service->transfer($lead, $official));
    }

    public function test_a_contact_who_writes_to_a_commercial_number_is_owned_by_it(): void
    {
        $official = $this->channel('oficial');
        $commercial = $this->channel('comercial');
        $lead = $this->lead('+55 47 99280-1006');
        $inbound = app(\App\Services\InboundMessageService::class);

        $inbound->store($official, $lead->telefone_e164, 'Oi', 'wamid-1', null, dispatchAutoReply: false);
        $this->assertNull($lead->fresh()->canal_responsavel_id);
        $this->assertNotNull($official->fresh()->ultimo_webhook_em);

        $inbound->store($commercial, $lead->telefone_e164, 'Oi de novo', 'wamid-2', null, dispatchAutoReply: false);
        $this->assertSame($commercial->id, $lead->fresh()->canal_responsavel_id);
        $this->assertDatabaseHas('lead_assignments', ['lead_id' => $lead->id, 'motivo' => LeadAssignment::CONVERSA]);
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected {$reason}");
        } catch (OutreachException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    private function draft(Lead $lead, int $etapa = 0): OutreachDraft
    {
        return OutreachDraft::create([
            'empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'etapa' => $etapa,
            'texto_final' => 'Oi! Como vocês recebem os pedidos hoje?', 'status' => 'draft',
        ]);
    }

    private function lead(string $telefone): Lead
    {
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria Bella', 'telefone' => $telefone]);
        app(ContactPermissionService::class)->grant($this->empresa, $lead->telefone_e164, 'written_request', 'Autorização explícita de teste, destinatário fictício.');

        return $lead;
    }

    private function channel(string $funcao, int $limit = 30): WhatsAppChannel
    {
        $id = uniqid('acc_');

        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => $id,
            'provider_token' => "token-{$id}", 'nome' => ucfirst($funcao), 'numero' => '+55479' . random_int(10000000, 99999999),
            'ativo' => true, 'funcao' => $funcao, 'limite_diario_prospeccao' => $limit,
        ]);
    }
}
