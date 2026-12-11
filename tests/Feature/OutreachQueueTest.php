<?php

namespace Tests\Feature;

use App\Jobs\SendOutreachDraftJob;
use App\Livewire\Leads\OutreachQueue;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class OutreachQueueTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->empresa = $this->empresa();
    }

    public function test_shows_only_the_empresa_drafts_with_a_wa_me_link(): void
    {
        $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));
        $other = $this->empresa();
        $this->draft($this->lead('Outra Loja', '(47) 99999-0000', $other));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee('Studio Bella')
            ->assertSee('https://wa.me/5547992801006')
            ->assertDontSee('Outra Loja');
    }

    public function test_a_message_to_a_referred_contact_is_marked(): void
    {
        $this->draft($this->lead('Studio Bella', '(47) 99280-1006'))->update(['indicacao' => true]);

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])->assertSee(__('messages.outreach_referred_contact'));
    }

    public function test_drafts_of_another_empresa_cannot_be_touched(): void
    {
        $foreign = $this->draft($this->lead('Outra Loja', '(47) 99999-0000', $this->empresa()));

        try {
            Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])->call('pular', $foreign->id);
        } catch (ModelNotFoundException) {
        }

        $this->assertSame('draft', $foreign->fresh()->status);
    }

    public function test_open_in_my_whatsapp_records_the_edited_message(): void
    {
        $draft = $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->call('enviadoPeloMeuWhatsApp', $draft->id, 'Oi, Carla! Texto editado.')
            ->assertDispatched('toast', type: 'success');

        $attempt = OutreachAttempt::sole();
        $this->assertSame('assisted', $attempt->canal);
        $this->assertSame('Oi, Carla! Texto editado.', $attempt->mensagem);
        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_card_explains_why_the_api_cannot_send(): void
    {
        app(ChannelHealthService::class)->pause($this->channel(), 'opt_out_rate');
        $draft = $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee(__('messages.outreach_channel_paused'))
            ->call('enviarPelaApi', $draft->id, 'Oi!')
            ->assertDispatched('toast', type: 'error', message: __('messages.outreach_channel_paused'));

        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_an_unlinked_number_does_not_take_api_sends(): void
    {
        $this->channel()->update(['status' => 'disconnected']);
        $draft = $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee(__('messages.outreach_channel_disconnected'))
            ->assertDontSee(__('messages.delivery_free'))
            ->call('enviarPelaApi', $draft->id, 'Oi!')
            ->assertDispatched('toast', type: 'error', message: __('messages.outreach_channel_disconnected'));

        $this->assertSame('draft', $draft->fresh()->status);
        Queue::assertNotPushed(SendOutreachDraftJob::class);
    }

    public function test_the_card_shows_the_lead_city_not_the_search_city(): void
    {
        $lead = $this->lead('Studio Bella', '(47) 99280-1006');
        $lead->update(['cidade' => 'Guabiruba', 'endereco' => 'Av. São Paulo, 123, Maringá - PR, 87030-025']);
        $this->draft($lead);

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee('Maringá')
            ->assertDontSee('Guabiruba');
    }

    public function test_batch_approval_schedules_what_can_go_through_the_api(): void
    {
        $this->channel();
        $ok = $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));
        $optedOut = $this->draft($this->lead('Barbearia X', '(47) 99280-1007'));
        $optedOut->lead->update(['opted_out_at' => now()]);

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->set('selecionados', [$ok->id, $optedOut->id])
            ->call('aprovarSelecionados')
            ->assertSet('selecionados', [])
            ->assertDispatched('toast', type: 'success');

        $this->assertSame('approved', $ok->fresh()->status);
        $this->assertSame('draft', $optedOut->fresh()->status);
        Queue::assertPushed(SendOutreachDraftJob::class, 1);
    }

    public function test_edits_are_kept_while_in_review(): void
    {
        $draft = $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->call('salvarTexto', $draft->id, '  Oi! Texto novo.  ');

        $this->assertSame('Oi! Texto novo.', $draft->fresh()->texto_final);
    }

    public function test_user_picks_an_angle_and_sees_the_fact_it_uses(): void
    {
        $draft = $this->draft($this->lead('Studio Bella', '(47) 99280-1006'));
        $draft->update([
            'variante_escolhida' => 'dor_do_segmento',
            'dor_hipotese'       => 'Clientes desistem quando ninguém responde',
            'variantes'          => [
                ['angulo' => 'observacao', 'mensagem' => 'Vi a nota 4,8 de vocês. Seria absurdo te mostrar uma ideia?', 'gancho_usado' => 'Nota 4,8 no Google'],
                ['angulo' => 'dor_do_segmento', 'mensagem' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?', 'gancho_usado' => null],
                ['angulo' => 'roteamento', 'mensagem' => 'É com você que falo sobre a agenda?', 'gancho_usado' => null],
            ],
        ]);

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee(__('messages.outreach_angle_roteamento'))
            ->assertSee('Clientes desistem quando ninguém responde')
            ->call('escolherVariante', $draft->id, 'observacao')
            ->assertSee('Nota 4,8 no Google')
            ->call('escolherVariante', $draft->id, 'inventado');

        $draft->refresh();
        $this->assertSame('observacao', $draft->variante_escolhida);
        $this->assertSame('Vi a nota 4,8 de vocês. Seria absurdo te mostrar uma ideia?', $draft->texto_final);
    }

    private function draft(Lead $lead): OutreachDraft
    {
        return OutreachDraft::create([
            'empresa_id'  => $lead->empresa_id,
            'lead_id'     => $lead->id,
            'texto_final' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?',
            'status'      => 'draft',
        ]);
    }

    private function lead(string $nome, string $telefone, ?Empresa $empresa = null): Lead
    {
        $lead = Lead::create(['empresa_id' => ($empresa ?? $this->empresa)->id, 'nome' => $nome, 'telefone' => $telefone]);
        if ($lead->telefone_e164) {
            app(\App\Services\Prospecting\ContactPermissionService::class)->grant(
                ($empresa ?? $this->empresa), $lead->telefone_e164, 'written_request', 'Autorização explícita de teste, destinatário fictício.');
        }

        return $lead;
    }

    private function channel(): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => 'acc_vendas', 'provider_token' => 'test-token', 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
    }

    private function empresa(): Empresa
    {
        return Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }
}
