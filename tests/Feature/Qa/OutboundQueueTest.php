<?php

namespace Tests\Feature\Qa;

use App\Livewire\Leads\OutreachQueue;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\Autopilot\OperationControl;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** QA: the review queue — first-contact reservation, retries, skipping and what the card offers. */
class OutboundQueueTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_a_draft_dropped_by_the_operation_pause_can_be_requested_again(): void
    {
        $empresa = $this->empresa();
        $this->channel($empresa);
        $lead = $this->lead($empresa);
        $first = $this->outreach()->request($lead, manual: true);

        app(OperationControl::class)->pause($empresa);
        $this->assertSame('skipped', $first->fresh()->status);
        $second = $this->outreach()->request($lead->fresh(), manual: true);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('generating', $second->status);
    }

    public function test_a_draft_that_failed_to_be_written_does_not_hold_the_number(): void
    {
        $empresa = $this->empresa();
        $this->channel($empresa);
        $lead = $this->lead($empresa);
        $first = $this->outreach()->request($lead);

        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('gerarAbordagem')->andReturn(null);
        $this->app->instance(AIService::class, $ai);
        app()->forgetInstance(OutreachService::class);
        $this->outreach()->prepare($first);
        $this->assertSame('failed', $first->fresh()->status);

        $second = $this->outreach()->request($lead->fresh());

        $this->assertNotSame($first->id, $second->id);
    }

    public function test_retrying_does_not_send_a_second_first_message_to_a_number_already_reached(): void
    {
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa, ['telefone' => '+55 47 99280-7001']);
        $failed = $this->draft($lead, $channel, ['status' => 'failed', 'erro' => 'send_failed']);
        $other = $this->lead($empresa, ['telefone' => '+55 47 99280-7001']);
        $this->draft($other, $channel, ['status' => 'sent', 'sent_at' => now()]);

        $this->outreach()->retry($failed, manual: true);
        $this->assertRefused('duplicate_phone', fn () => $this->outreach()->approve($failed->fresh(), manual: true));
        $this->assertRefused('duplicate_phone', fn () => $this->outreach()->markAssisted($failed->fresh(), 'Oi!'));
    }

    public function test_cancelling_a_stale_card_does_not_rewrite_a_message_already_sent(): void
    {
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $draft = $this->draft($this->lead($empresa), $channel, ['status' => 'approved', 'scheduled_for' => now()]);
        $stale = $draft->fresh();
        $draft->update(['status' => 'sent', 'sent_at' => now()]);

        $this->outreach()->skip($stale);

        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_the_card_does_not_offer_whatsapp_to_a_contact_who_opted_out(): void
    {
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa);
        $this->draft($lead, $channel);
        $lead->update(['opted_out_at' => now()]);

        Livewire::actingAs($empresa->user)->test(OutreachQueue::class, ['empresa' => $empresa])
            ->assertSee($lead->nome)
            ->assertDontSee('wa.me');
    }

    public function test_in_production_a_number_without_permission_is_offered_no_way_out(): void
    {
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa);
        \App\Models\ContactPermission::where('empresa_id', $empresa->id)->delete();
        $draft = $this->draft($lead, $channel);
        $this->app['env'] = 'production';

        $this->assertRefused('permission_required', fn () => $this->outreach()->approve($draft, manual: true));
        Livewire::actingAs($empresa->user)->test(OutreachQueue::class, ['empresa' => $empresa])
            ->assertSee('prospecting.permission_required')
            ->assertDontSee('wa.me');
    }

    public function test_the_card_still_offers_whatsapp_when_only_the_api_is_unavailable(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        $this->draft($lead, null);

        Livewire::actingAs($empresa->user)->test(OutreachQueue::class, ['empresa' => $empresa])
            ->assertSee('wa.me');
    }

    public function test_the_queue_counts_the_commercial_number_not_the_official_default(): void
    {
        $empresa = $this->empresa();
        $official = $this->channel($empresa);
        $official->update(['funcao' => 'oficial', 'is_default' => true, 'nome' => 'Oficial']);
        $commercial = $this->channel($empresa);
        $commercial->update(['is_default' => false, 'nome' => 'Comercial Ana', 'limite_diario_prospeccao' => 7]);
        $commercial->update(['prospeccao_pausada_at' => now(), 'pausa_motivo' => 'quality_low']);

        Livewire::actingAs($empresa->user)->test(OutreachQueue::class, ['empresa' => $empresa])
            ->assertSee(__('messages.daily_limit_usage', ['used' => 0, 'limit' => 7]))
            ->assertSee('Comercial Ana');
    }

    private function outreach(): OutreachService
    {
        return app(OutreachService::class);
    }

    private function draft(Lead $lead, ?WhatsAppChannel $channel, array $attributes = []): OutreachDraft
    {
        return OutreachDraft::create($attributes + [
            'empresa_id'          => $lead->empresa_id,
            'lead_id'             => $lead->id,
            'whatsapp_channel_id' => $channel?->id,
            'texto_final'         => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?',
            'status'              => 'draft',
        ]);
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected refusal: {$reason}");
        } catch (OutreachException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
