<?php

namespace App\Services\PostSale;

use App\Models\Conversation;
use App\Models\CustomerMilestone;
use App\Models\IntegrationEvent;
use App\Models\Lead;
use App\Models\VeddiCliente;
use App\Services\Handoff\HandoffService;
use App\Services\Prospecting\OutreachService;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Turns a Veddi event into confirmed facts about the customer (spec §8). Only contract events
 * (trial.started, subscription.*) carry the customer's contact; order events describe the
 * restaurant's own clients and never feed a phone. Test orders don't count, a cancelled first
 * order takes its milestone back, and the stage is derived from the milestones, so an event that
 * arrives late never moves the customer back.
 */
class VeddiEventProcessor
{
    private const CONTRACT_EVENTS = ['trial.started', 'subscription.activated', 'subscription.cancelled'];

    private const COMPLETED = ['completed', 'concluido', 'concluído', 'finalizado', 'entregue', 'delivered', 'done'];
    private const CANCELLED = ['cancelled', 'canceled', 'cancelado', 'rejected', 'recusado', 'refunded'];

    /** Milestones that may repeat (re-subscribe): the latest occurrence wins; the others keep the first. */
    private const LATEST_WINS = [CustomerMilestone::ACTIVATED, CustomerMilestone::CANCELLED];

    public function __construct(
        private readonly PostSaleJourney $journey,
        private readonly HandoffService $handoffs,
    ) {}

    public function process(IntegrationEvent $event): void
    {
        $data = is_array($event->payload) ? $event->payload : [];
        $company = $event->external_company_id;
        if ($company === null) {
            $this->finish($event, IntegrationEvent::IGNORED, 'sem_empresa_externa');

            return;
        }
        $at = CarbonImmutable::parse($event->occurred_at ?? $event->created_at);

        $cliente = VeddiCliente::firstOrCreate(
            ['empresa_id' => $event->empresa_id, 'external_company_id' => $company],
            ['etapa' => VeddiCliente::ETAPA_DESCONHECIDA],
        );
        if (in_array($event->evento, self::CONTRACT_EVENTS, true)) {
            $this->updateContact($cliente, $data);
        }

        $outcome = DB::transaction(fn () => $this->apply($event, $cliente, $data, $at));
        if ($outcome !== null) {
            $this->finish($event, IntegrationEvent::IGNORED, $outcome);

            return;
        }

        $cliente->forceFill([
            'etapa' => $this->stage($cliente),
            'ultimo_evento_em' => $cliente->ultimo_evento_em === null || $at->gt($cliente->ultimo_evento_em) ? $at : $cliente->ultimo_evento_em,
        ])->save();

        if ($cliente->lead_id && in_array($event->evento, ['trial.started', 'subscription.activated'], true)
            && ($lead = $cliente->lead()->where('empresa_id', $cliente->empresa_id)->first())) {
            app(\App\Services\Prospecting\FollowUpCadence::class)->stop($lead);
            \App\Models\OpportunityTask::where('empresa_id', $cliente->empresa_id)->where('lead_id', $lead->id)
                ->where('kind', 'check_registration')->where('status', 'open')
                ->update(['status' => 'done', 'completed_at' => now()]);
        }
        if ($event->evento === 'subscription.activated' && $cliente->etapa === VeddiCliente::ETAPA_ATIVO) {
            $this->convertLead($cliente);
        }
        if ($event->evento === 'subscription.cancelled' && $cliente->etapa === VeddiCliente::ETAPA_CANCELADO) {
            $this->openCase($cliente, 'cancelamento');
        }

        $this->finish($event, IntegrationEvent::PROCESSED);
        $this->journey->advance($cliente->fresh());
    }

    /** @return string|null why the event changed nothing, or null when it was applied */
    private function apply(IntegrationEvent $event, VeddiCliente $cliente, array $data, CarbonImmutable $at): ?string
    {
        $status = mb_strtolower((string) ($data['status'] ?? ''));
        $orderId = self::scalar($data['order_id'] ?? $data['id'] ?? null);

        switch (true) {
            case $event->evento === 'trial.started':
                $this->milestone($event, $cliente, CustomerMilestone::TRIAL, $at);
                break;
            case $event->evento === 'subscription.activated':
                $this->milestone($event, $cliente, CustomerMilestone::ACTIVATED, $at, self::scalar($data['subscription_id'] ?? null));
                if (is_array($data['modulos'] ?? $data['modules'] ?? null)) {
                    $cliente->modulos = array_slice(array_values(array_filter(
                        array_map(fn ($m) => is_scalar($m) ? mb_substr((string) $m, 0, 40) : null, $data['modulos'] ?? $data['modules']),
                    )), 0, 20);
                }
                break;
            case $event->evento === 'subscription.cancelled':
                $this->milestone($event, $cliente, CustomerMilestone::CANCELLED, $at, self::scalar($data['subscription_id'] ?? null));
                break;
            case $event->evento === 'onboarding.step_completed':
                $step = mb_strtolower((string) ($data['step'] ?? $data['etapa'] ?? ''));
                if (!preg_match('/^[a-z0-9_.-]{1,40}$/', $step)) {
                    return 'etapa_invalida';
                }
                $this->milestone($event, $cliente, CustomerMilestone::ONBOARDING_PREFIX . $step, $at);
                break;
            case $event->evento === 'menu.published':
                $this->milestone($event, $cliente, CustomerMilestone::MENU, $at);
                break;
            case str_starts_with($event->evento, 'order.'):
                if (self::isTest($data)) {
                    return 'pedido_teste';
                }
                if ($event->evento === 'order.completed' || in_array($status, self::COMPLETED, true)) {
                    $this->milestone($event, $cliente, CustomerMilestone::FIRST_ORDER, $at, $orderId);
                    break;
                }
                if ($event->evento === 'order.cancelled' || in_array($status, self::CANCELLED, true)) {
                    $taken = $orderId !== null && CustomerMilestone::where('veddi_cliente_id', $cliente->id)
                        ->where('marco', CustomerMilestone::FIRST_ORDER)->where('referencia', $orderId)->delete();
                    if (!$taken) {
                        return 'sem_efeito';
                    }
                    break;
                }

                return 'sem_efeito';
            case str_starts_with($event->evento, 'branch.'):
                $this->updateBranch($cliente, $event->evento, $data);
                break;
            default:
                return 'evento_nao_usado';
        }

        $cliente->save();

        return null;
    }

    private function milestone(IntegrationEvent $event, VeddiCliente $cliente, string $marco, CarbonImmutable $at, ?string $ref = null): void
    {
        $current = CustomerMilestone::where('veddi_cliente_id', $cliente->id)->where('marco', $marco)->lockForUpdate()->first();
        if ($current === null) {
            CustomerMilestone::create([
                'empresa_id' => $cliente->empresa_id, 'veddi_cliente_id' => $cliente->id, 'marco' => $marco,
                'referencia' => $ref, 'occurred_at' => $at, 'integration_event_id' => $event->id,
            ]);

            return;
        }
        $replace = in_array($marco, self::LATEST_WINS, true) ? $at->gt($current->occurred_at) : $at->lt($current->occurred_at);
        if ($replace) {
            $current->update(['occurred_at' => $at, 'referencia' => $ref, 'integration_event_id' => $event->id]);
        }
    }

    /** Cancelled when the latest cancellation is not older than the latest start. */
    private function stage(VeddiCliente $cliente): string
    {
        $times = CustomerMilestone::where('veddi_cliente_id', $cliente->id)
            ->whereIn('marco', [CustomerMilestone::TRIAL, CustomerMilestone::ACTIVATED, CustomerMilestone::CANCELLED])
            ->pluck('occurred_at', 'marco')->map(fn ($t) => CarbonImmutable::parse($t));

        $trial = $times[CustomerMilestone::TRIAL] ?? null;
        $active = $times[CustomerMilestone::ACTIVATED] ?? null;
        $cancelled = $times[CustomerMilestone::CANCELLED] ?? null;
        $start = collect([$trial, $active])->filter()->max();

        return match (true) {
            $cancelled !== null && ($start === null || $cancelled->gte($start)) => VeddiCliente::ETAPA_CANCELADO,
            $active !== null => VeddiCliente::ETAPA_ATIVO,
            $trial !== null => VeddiCliente::ETAPA_TRIAL,
            default => VeddiCliente::ETAPA_DESCONHECIDA,
        };
    }

    private function updateContact(VeddiCliente $cliente, array $data): void
    {
        $contact = is_array($data['contato'] ?? $data['contact'] ?? null) ? ($data['contato'] ?? $data['contact']) : [];
        $company = is_array($data['empresa'] ?? $data['company'] ?? null) ? ($data['empresa'] ?? $data['company']) : [];
        $country = $cliente->empresa?->country ?: 'BR';

        $phone = Phone::canonical(self::scalar($contact['telefone'] ?? $contact['phone'] ?? null), $country);
        $name = self::scalar($contact['nome'] ?? $contact['name'] ?? null);
        $store = self::scalar($company['nome'] ?? $company['name'] ?? $data['company_name'] ?? null);

        $cliente->fill(array_filter([
            'telefone_e164' => $phone,
            'contato_nome' => $name !== null ? mb_substr($name, 0, 120) : null,
            'nome' => $store !== null ? mb_substr($store, 0, 255) : null,
        ], fn ($v) => $v !== null));

        if (is_array($data['filiais'] ?? $data['branches'] ?? null)) {
            $cliente->filiais = self::branches($data['filiais'] ?? $data['branches']);
        }
        if ($cliente->lead_id === null && $cliente->telefone_e164) {
            $cliente->lead_id = Lead::where('empresa_id', $cliente->empresa_id)
                ->where('telefone_e164', $cliente->telefone_e164)->value('id');
        }
        $cliente->save();
    }

    private function updateBranch(VeddiCliente $cliente, string $event, array $data): void
    {
        $id = self::scalar($data['id'] ?? $data['branch_id'] ?? null);
        if ($id === null) {
            return;
        }
        $branches = collect($cliente->filiais ?? [])->keyBy('id');
        if (in_array($event, ['branch.deleted', 'branch.removed'], true)) {
            $branches->forget($id);
        } else {
            $branches[$id] = ['id' => $id, 'nome' => mb_substr((string) (self::scalar($data['nome'] ?? $data['name'] ?? null) ?? ''), 0, 120)];
        }
        $cliente->filiais = $branches->values()->take(50)->all();
    }

    private function convertLead(VeddiCliente $cliente): void
    {
        $lead = $cliente->lead;
        if ($lead && !in_array($lead->status, ['convertido', 'descartado'], true)) {
            app(OutreachService::class)->setStatus($lead, 'convertido');
        }
    }

    /** A cancellation reaches the team as a case when the customer already talks to us. */
    private function openCase(VeddiCliente $cliente, string $motivo): void
    {
        if (!$cliente->telefone_e164) {
            return;
        }
        $conversation = Conversation::where('empresa_id', $cliente->empresa_id)
            ->where('telefone_e164', $cliente->telefone_e164)->latest('last_message_at')->first();
        if ($conversation) {
            $this->handoffs->open($conversation, $motivo,
                __('post_sale.case_cancelled', ['loja' => $cliente->nome ?: $cliente->external_company_id], $cliente->empresa?->locale ?: 'pt_BR'),
                $cliente->lead);
        }
    }

    private function finish(IntegrationEvent $event, string $status, ?string $why = null): void
    {
        $event->forceFill(['status' => $status, 'erro' => $why, 'processed_at' => now()])->save();
    }

    private static function isTest(array $data): bool
    {
        foreach (['test', 'is_test', 'teste', 'sandbox'] as $key) {
            if (filter_var($data[$key] ?? false, FILTER_VALIDATE_BOOL)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{id: string, nome: string}> */
    private static function branches(array $items): array
    {
        $out = [];
        foreach (array_slice($items, 0, 50) as $item) {
            $id = is_array($item) ? self::scalar($item['id'] ?? null) : null;
            if ($id !== null) {
                $out[] = ['id' => $id, 'nome' => mb_substr((string) (self::scalar($item['nome'] ?? $item['name'] ?? null) ?? ''), 0, 120)];
            }
        }

        return $out;
    }

    private static function scalar(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 80) : null;
    }
}
