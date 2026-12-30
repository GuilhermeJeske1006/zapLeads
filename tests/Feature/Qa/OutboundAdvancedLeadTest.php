<?php

namespace Tests\Feature\Qa;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A lead that moved on in the funnel gets no cold introduction, even one already approved. */
class OutboundAdvancedLeadTest extends TestCase
{
    use RefreshDatabase;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi']);
        $this->lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Cantina', 'telefone' => '+5544999990001', 'source' => 'internet', 'status' => 'abordado']);
    }

    #[DataProvider('advanced')]
    public function test_moving_the_lead_on_takes_its_first_message_out_of_the_queue(string $status): void
    {
        $draft = $this->draft();

        app(OutreachService::class)->setStatus($this->lead, $status);

        $this->assertSame(['skipped', 'lead_moved', null], [$draft->fresh()->status, $draft->fresh()->erro, $draft->fresh()->primeiro_contato_chave]);
    }

    public static function advanced(): array
    {
        return [['respondeu'], ['reuniao'], ['proposta'], ['convertido'], ['descartado']];
    }

    public function test_a_reply_takes_it_out_too(): void
    {
        $draft = $this->draft();

        app(OutreachService::class)->registerReply($this->lead);

        $this->assertSame('skipped', $draft->fresh()->status);
    }

    public function test_the_message_to_a_referred_contact_and_earlier_stages_are_kept(): void
    {
        $referral = $this->draft(['indicacao' => true]);
        app(OutreachService::class)->setStatus($this->lead, 'respondeu');
        $this->assertSame('approved', $referral->fresh()->status);

        $referral->update(['status' => 'skipped']);
        $first = $this->draft();
        app(OutreachService::class)->setStatus($this->lead, 'abordado');
        $this->assertSame('approved', $first->fresh()->status);
    }

    private function draft(array $extra = []): OutreachDraft
    {
        return OutreachDraft::create([
            'empresa_id' => $this->lead->empresa_id, 'lead_id' => $this->lead->id,
            'texto_final' => 'Oi!', 'status' => 'approved', 'scheduled_for' => now()->addHour(), ...$extra,
        ]);
    }
}
