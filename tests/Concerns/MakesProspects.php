<?php

namespace Tests\Concerns;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use Illuminate\Support\Str;

/** An empresa ready to prospect, and its leads. */
trait MakesProspects
{
    private function empresa(array $attributes = []): Empresa
    {
        $user = User::factory()->create();
        $user->forceFill(['onboarding_completed_at' => now()])->save();

        return Empresa::create($attributes + [
            'user_id'           => $user->id,
            'nome'              => 'Agenda Fácil',
            'cidade'            => 'Blumenau',
            'latitude'          => -26.9194,
            'longitude'         => -49.0661,
            'raio_atendimento'  => 5,
            'descricao_empresa' => 'Sistema de agendamento para salões',
            'tipo_cliente_alvo' => 'barbearias, salões de beleza',
        ])->fresh();
    }

    private function channel(Empresa $empresa): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id'          => $empresa->id,
            'provider'            => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => Str::random(8),
            'provider_token'      => 'token',
            'nome'                => 'Principal',
            'numero'              => '+5547999990000',
            'is_default'          => true,
            'ativo'               => true,
        ]);
    }

    private function lead(Empresa $empresa, array $attributes = []): Lead
    {
        static $n = 0;
        $n++;

        $lead = Lead::create($attributes + [
            'empresa_id'  => $empresa->id,
            'nome'        => "Barbearia {$n}",
            'telefone'    => sprintf('+55 47 99280-%04d', $n),
            'source'      => 'internet',
            'status'      => 'novo',
            'lead_score'  => 70,
            'ai_insights' => ['match_score' => 90],
        ])->fresh();
        $this->permit($lead);

        return $lead;
    }

    private function permit(Lead $lead): void
    {
        if ($lead->telefone_e164) {
            app(\App\Services\Prospecting\ContactPermissionService::class)->grant(
                $lead->empresa, $lead->telefone_e164, 'written_request', 'Autorização explícita de teste, destinatário fictício.');
        }
    }

    /** The lead was already approached: ReplyPlaybook leads the conversation. */
    private function approached(Lead $lead): OutreachDraft
    {
        $lead->update(['status' => 'respondeu']);

        return OutreachDraft::create([
            'empresa_id'  => $lead->empresa_id,
            'lead_id'     => $lead->id,
            'status'      => 'sent',
            'texto_final' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?',
            'sent_at'     => now(),
        ]);
    }
}
