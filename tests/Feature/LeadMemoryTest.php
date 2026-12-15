<?php

namespace Tests\Feature;

use App\Jobs\UpdateLeadMemoryJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\Meeting;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\Prospecting\LeadMemory;
use App\Services\Prospecting\OutreachWriter;
use App\Services\Prospecting\ReplyPlaybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/** What was said to the pizzeria's front desk is known when the owner answers, and when we call back. */
class LeadMemoryTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '+554733334444';
    private const OWNER = '+5547996918841';

    private Empresa $empresa;
    private Lead $lead;
    private Conversation $front;
    private Conversation $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'timezone' => 'America/Sao_Paulo']);
        $channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7',
            'webhook_hmac_key' => str_repeat('k', 32), 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
        $this->lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria Bella Napoli', 'telefone' => self::OWNER, 'source' => 'internet',
            'status' => 'respondeu', 'decisor_nome' => 'CARLA SOUZA', 'estrategia' => 'direto',
        ]);
        foreach ([self::COMPANY, self::OWNER] as $i => $phone) {
            LeadContact::create([
                'lead_id' => $this->lead->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => $phone, 'valor_e164' => $phone,
                'line_type' => 'mobile', 'origem' => $i ? 'indicacao' : 'google_places', 'origens' => [$i ? 'indicacao' : 'google_places'],
                'tem_whatsapp' => true, 'confianca' => 80, 'is_primary' => (bool) $i,
            ]);
        }
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'etapa' => 0, 'status' => 'sent', 'sent_at' => now()->subDays(3), 'texto_final' => 'Oi! Vocês anotam pedidos pelo WhatsApp?']);

        // The front desk answered earlier and passed the owner's number.
        $this->front = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'telefone' => self::COMPANY, 'telefone_e164' => self::COMPANY,
            'status' => 'active', 'whatsapp_channel_id' => $channel->id, 'papel_contato' => 'empresa', 'last_message_at' => now()->subDay(),
        ]);
        $this->front->messages()->create(['sender' => 'user', 'message' => 'Oi! Vocês anotam pedidos pelo WhatsApp?', 'type' => 'text', 'status' => 'sent']);
        $this->front->messages()->create(['sender' => 'lead', 'message' => 'Anotamos tudo na mão, é uma correria no sábado. Fala com a Carla, ela é a dona.', 'type' => 'text', 'status' => 'delivered']);

        $this->owner = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'telefone' => self::OWNER, 'telefone_e164' => self::OWNER,
            'status' => 'active', 'whatsapp_channel_id' => $channel->id, 'last_inbound_at' => now(), 'last_message_at' => now(),
        ]);
        $this->owner->messages()->create(['sender' => 'lead', 'message' => 'Oi, quem é?', 'type' => 'text', 'status' => 'delivered']);
    }

    public function test_the_owners_conversation_sees_what_the_front_desk_said(): void
    {
        $timeline = LeadMemory::timeline($this->lead, $this->owner);

        $this->assertStringContainsString('[conversa com a equipe da empresa', $timeline);
        $this->assertStringContainsString('contato: Anotamos tudo na mão, é uma correria no sábado.', $timeline);
        $this->assertStringContainsString('primeira mensagem enviada em', $timeline);
        // The conversation being answered is already in the prompt.
        $this->assertStringNotContainsString('Oi, quem é?', $timeline);

        $system = ReplyPlaybook::for($this->owner)['system'];
        $this->assertStringContainsString('HISTORICO_DO_LEAD', $system);
        $this->assertStringContainsString('correria no sábado', $system);
    }

    public function test_a_conversation_blocked_by_an_opt_out_or_wrong_number_is_left_out(): void
    {
        $this->front->update(['status' => 'blocked']);

        $this->assertStringNotContainsString('correria', (string) LeadMemory::timeline($this->lead, $this->owner));
        $this->assertSame([$this->owner->id], LeadMemory::conversations($this->lead)->pluck('id')->all());
    }

    public function test_meetings_and_callbacks_are_events_of_the_timeline(): void
    {
        Meeting::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'conversation_id' => $this->owner->id,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(30), 'slot_key' => 'k1',
        ]);

        $this->assertStringContainsString('reunião de', LeadMemory::timeline($this->lead, $this->owner));
    }

    public function test_the_memory_is_written_from_all_conversations_and_keeps_no_phone(): void
    {
        config(['prospecting.memoria_ia' => true]);
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('resumirLead')->once()->withArgs(function (array $anterior, string $conversas) {
            return $anterior === [] && str_contains($conversas, '[a equipe da empresa] contato: Anotamos tudo na mão')
                && str_contains($conversas, '[outra pessoa] contato: Oi, quem é?');
        })->andReturn([
            'resumo' => 'Pizzaria anota pedidos à mão; a dona é a Carla. Ligue para +55 47 99691-8841.', 'pessoas' => [['papel' => 'dono', 'nome' => 'Carla'], ['papel' => 'ceo', 'nome' => 'X']],
            'interesses' => ['pedidos pelo WhatsApp'], 'objecoes' => [], 'combinados' => [], 'ja_respondeu' => ['anota pedidos à mão'],
            'preferencias' => '', 'proximo_passo' => 'apresentar o fluxo de pedidos',
        ]);
        $this->app->instance(AIService::class, $ai);

        $this->assertTrue(app(LeadMemory::class)->remember($this->lead));

        $memory = $this->lead->fresh()->memoria;
        $this->assertSame('Pizzaria anota pedidos à mão; a dona é a Carla. Ligue para .', $memory['resumo']);
        $this->assertSame([['papel' => 'dono', 'nome' => 'Carla']], $memory['pessoas']);
        $this->assertSame(['anota pedidos à mão'], $memory['ja_respondeu']);
        $this->assertArrayNotHasKey('objecoes', $memory);
        $this->assertNotNull($this->lead->fresh()->memoria_atualizada_em);

        // It reaches every message written for the lead, whichever number it goes to.
        $this->assertSame($memory, OutreachWriter::leadData($this->lead->fresh())['memoria_do_lead']);
        $this->assertStringContainsString('"ja_respondeu":["anota pedidos à mão"]', ReplyPlaybook::for($this->owner)['system']);
    }

    public function test_nothing_new_nothing_to_summarize(): void
    {
        config(['prospecting.memoria_ia' => true]);
        $this->lead->update(['memoria' => ['resumo' => 'x'], 'memoria_atualizada_em' => now()->addMinute()]);
        $this->app->instance(AIService::class, Mockery::mock(AIService::class));

        $this->assertFalse(app(LeadMemory::class)->remember($this->lead->fresh()));
    }

    public function test_a_lead_who_opted_out_is_not_summarized(): void
    {
        config(['prospecting.memoria_ia' => true]);
        $this->lead->update(['opted_out_at' => now()]);
        $this->app->instance(AIService::class, Mockery::mock(AIService::class));

        $this->assertFalse(app(LeadMemory::class)->remember($this->lead->fresh()));
    }

    public function test_an_inbound_message_schedules_one_update_for_the_lead(): void
    {
        config(['prospecting.memoria_ia' => true]);
        Queue::fake([UpdateLeadMemoryJob::class, \App\Jobs\AutoRespondJob::class]);
        $this->mock(\App\Services\OptOutDetector::class)->shouldReceive('isOptOut')->andReturn(false);
        $message = $this->owner->messages()->latest('id')->first();

        app(\App\Services\InboundMessageService::class)->process($message);

        Queue::assertPushed(UpdateLeadMemoryJob::class, fn ($job) => $job->leadId === $this->lead->id);
    }
}
