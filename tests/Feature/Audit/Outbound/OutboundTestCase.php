<?php

namespace Tests\Feature\Audit\Outbound;

use App\Jobs\DraftFollowUpJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/**
 * Shared setup of the outbound audit: Tuesday 10:00 in São Paulo, one linked WuzAPI number, the
 * queue faked for the jobs that are delayed (SendWhatsAppMessageJob runs at once).
 */
abstract class OutboundTestCase extends TestCase
{
    use MakesProspects {
        empresa as protected;
        channel as protected;
        lead as protected;
        permit as protected;
    }
    use RefreshDatabase;

    protected Empresa $company;
    protected WhatsAppChannel $number;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake([SendOutreachDraftJob::class, GenerateOutreachDraftJob::class, DraftFollowUpJob::class]);
        $this->fakeWuzapi();
        $this->company = $this->empresa(['timezone' => 'America/Sao_Paulo']);
        $this->number = $this->channel($this->company);
    }

    protected function outreach(): OutreachService
    {
        return app(OutreachService::class);
    }

    protected function draftFor(Lead $lead, array $attributes = []): OutreachDraft
    {
        return OutreachDraft::create($attributes + [
            'empresa_id'  => $lead->empresa_id,
            'lead_id'     => $lead->id,
            'status'      => 'draft',
            'texto_final' => 'Oi! Como vocês organizam os horários hoje?',
        ]);
    }

    /** Moves the clock to the draft's slot and runs its job, as the worker would. */
    protected function runSlot(OutreachDraft $draft): OutreachDraft
    {
        $slot = $draft->fresh()->scheduled_for;
        if ($slot?->isFuture()) {
            $this->travelTo($slot->copy()->addSeconds(30));
        }
        (new SendOutreachDraftJob($draft->id))->handle($this->outreach());

        return $draft->fresh();
    }

    protected function sent(OutreachDraft $draft): OutreachDraft
    {
        $this->outreach()->approve($draft);

        return $this->runSlot($draft);
    }

    /** The draft's scheduled slot on the company's clock. */
    protected function localSlot(OutreachDraft $draft): string
    {
        return $draft->fresh()->scheduled_for->copy()->setTimezone('America/Sao_Paulo')->format('D Y-m-d H:i');
    }

    protected function messagesTo(string $e164): int
    {
        return Message::where('sender', 'user')
            ->whereHas('conversation', fn ($q) => $q->where('telefone_e164', $e164))->count();
    }

    protected function refusal(callable $action): ?string
    {
        try {
            $action();
        } catch (OutreachException $e) {
            return $e->reason;
        }

        return null;
    }
}
