<?php

namespace App\Services\Simulator;

use App\Models\CustomerMilestone;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\IntegrationEvent;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Services\PostSale\PostSaleJourney;
use App\Services\PostSale\VeddiEventProcessor;
use Illuminate\Support\Str;

class CompanyJourney
{
    private const EVENTS = [
        'trial' => 'trial.started',
        'activation' => 'subscription.activated',
        'onboarding' => 'onboarding.step_completed',
        'menu' => 'menu.published',
        'order' => 'order.completed',
        'cancel' => 'subscription.cancelled',
    ];

    public function checks(Empresa $empresa): array
    {
        $channels = $empresa->whatsappChannels()->sendable()->get();

        return [
            'profile' => filled($empresa->nome) && filled($empresa->oferta_principal),
            'operation' => !$empresa->operacao_pausada_at,
            'bot' => (bool) $empresa->bot_ativo,
            'commercial' => $channels->contains(fn ($c) => $c->mayProspect() && $c->limite_diario_prospeccao > 0),
            'calendar' => (bool) $empresa->agenda_ativa,
            'links' => filled($empresa->link_teste) && filled($empresa->link_contratacao),
            'official' => $channels->contains(fn ($c) => $c->isOfficial() && !$c->isUnlinked()),
            'integration' => filled($empresa->veddi_webhook_token) && filled($empresa->veddi_webhook_secret),
            'post' => (bool) $empresa->pos_venda_ativo,
        ];
    }

    /** Called only inside SimulatorSandbox. */
    public function progress(Lead $lead): array
    {
        $sent = Message::whereIn('status', ['sent', 'delivered', 'read']);
        $events = IntegrationEvent::where('status', IntegrationEvent::PROCESSED)->pluck('evento');
        $post = (clone $sent)->where('automation_purpose', PostSaleJourney::PURPOSE)->count();

        return [
            'draft' => OutreachDraft::whereNotNull('texto_final')->exists(),
            'outreach' => OutreachDraft::where('status', 'sent')->exists(),
            'reply' => Message::where('sender', 'lead')->exists(),
            'assistant' => $sent->where('ai_generated', true)->whereNull('outreach_draft_id')->exists(),
            'meeting' => $lead->meetings->contains(fn ($m) => $m->status !== 'cancelled'),
            'trial' => $events->contains(self::EVENTS['trial']),
            'welcome' => $post >= 1 && CustomerMilestone::where('marco', CustomerMilestone::WELCOME_SENT)->exists(),
            'activation' => $events->contains(self::EVENTS['activation']) && $lead->status === 'convertido',
            'onboarding' => $events->contains(self::EVENTS['onboarding']),
            'menu' => $events->contains(self::EVENTS['menu']),
            'order' => $events->contains(self::EVENTS['order']),
            'congrats' => $post >= 2 && CustomerMilestone::where('marco', CustomerMilestone::FIRST_ORDER_SENT)->exists(),
            'cancel' => $events->contains(self::EVENTS['cancel']),
            'handoff' => HandoffCase::where('motivo', 'cancelamento')->exists(),
        ];
    }

    public function officialChannel(Empresa $empresa, ?string $assistant): void
    {
        if ($empresa->getConnectionName() !== 'simulador') {
            throw new \LogicException(__('simulator.sequence_error'));
        }

        WhatsAppChannel::firstOrCreate(['empresa_id' => $empresa->id, 'funcao' => WhatsAppChannel::FUNCAO_OFICIAL], [
            'nome' => 'Oficial', 'assistente_nome' => $assistant, 'numero' => '+5547900000002', 'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => 'oficial', 'provider_token' => 'oficial', 'webhook_hmac_key' => 'oficial',
            'status' => 'connected', 'ativo' => true, 'is_default' => false,
        ]);
    }

    public function next(array $progress): ?string
    {
        return collect(self::EVENTS)->keys()->first(fn ($key) => !$progress[$key]);
    }

    public function advance(int $empresaId, string $step): void
    {
        $sandbox = app(SimulatorSandbox::class);
        if (!$sandbox->exists($empresaId)) {
            throw new \LogicException(__('simulator.sequence_error'));
        }

        $sandbox->run($empresaId, function () use ($step) {
            $lead = Lead::firstOrFail();
            $progress = $this->progress($lead);
            $next = $this->next($progress);
            if (!$progress['outreach'] || $lead->isOptedOut() || $next !== $step) {
                throw new \LogicException(__('simulator.sequence_error'));
            }

            $empresa = Empresa::firstOrFail();
            $empresa->update(['pos_venda_ativo' => true]);
            // Simulations created before the journey screen only have a commercial channel.
            $this->officialChannel($empresa, null);

            $event = IntegrationEvent::create([
                'empresa_id' => $empresa->id, 'provedor' => 'veddi', 'event_id' => (string) Str::uuid(),
                'evento' => self::EVENTS[$step], 'external_company_id' => 'sim', 'schema_version' => 'v1',
                'occurred_at' => now(), 'status' => IntegrationEvent::RECEIVED,
                'payload' => [
                    'empresa' => ['nome' => $lead->nome],
                    'contato' => ['telefone' => $lead->telefone_e164, 'nome' => $lead->decisor_nome],
                    'step' => 'perfil', 'order_id' => 'sim-1',
                ],
            ]);
            app(VeddiEventProcessor::class)->process($event);
            if (!$this->progress($lead->fresh())[$step]) {
                throw new \LogicException(__('simulator.sequence_error'));
            }
        });
    }
}
