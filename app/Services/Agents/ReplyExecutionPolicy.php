<?php

namespace App\Services\Agents;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\UsageRecord;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\UsageLedgerService;

class ReplyExecutionPolicy
{
    public function blockedReason(?Empresa $empresa, string $metric = UsageRecord::METRIC_LEGACY_REPLY): ?string
    {
        return $this->haltReason($empresa)
            ?? ($empresa ? app(UsageLedgerService::class)->checkQuota($empresa, $metric)['reason'] : null);
    }

    public function haltReason(?Empresa $empresa): ?string
    {
        if ($empresa?->operacao_pausada_at) {
            return 'operation_paused';
        }

        if (app(KillSwitchService::class)->isHalted($empresa, KillSwitchService::SCOPE_AGENT_ENGINE)) {
            return 'agent_kill_switch';
        }

        return null;
    }

    public function auditBlock(Conversation $conversation, string $reason, ?string $correlationId = null): void
    {
        app(AuditLogger::class)->record(
            'agent.reply_blocked', empresa: $conversation->empresa, targetType: 'conversation',
            targetId: $conversation->id, context: ['reason' => $reason], correlationId: $correlationId,
        );
    }
}
