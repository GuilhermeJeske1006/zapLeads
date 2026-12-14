<?php

namespace App\Services\Tools;

use App\Models\ApprovalRequest;
use App\Models\User;
use InvalidArgumentException;

/** Authorizes human decisions on critical tool actions, strictly scoped by tenant membership. */
class ApprovalService
{
    public function approve(ApprovalRequest $approval, User $user, ?string $note = null): ApprovalRequest
    {
        $this->assertCanDecide($approval, $user);

        if ($approval->status !== ApprovalRequest::STATUS_PENDING) {
            throw new InvalidArgumentException("Solicitação já finalizada ({$approval->status}).");
        }
        if ($approval->isExpired()) {
            $approval->update(['status' => ApprovalRequest::STATUS_EXPIRED]);
            throw new InvalidArgumentException('Solicitação de aprovação expirada.');
        }

        $approval->update([
            'status' => ApprovalRequest::STATUS_APPROVED,
            'decided_by_user_id' => $user->id,
            'decided_at' => now(),
            'decision_note' => $note ? mb_substr(trim($note), 0, 300) : null,
        ]);

        return $approval->refresh();
    }

    public function reject(ApprovalRequest $approval, User $user, ?string $note = null): ApprovalRequest
    {
        $this->assertCanDecide($approval, $user);

        if ($approval->status !== ApprovalRequest::STATUS_PENDING) {
            throw new InvalidArgumentException("Solicitação já finalizada ({$approval->status}).");
        }

        $approval->update([
            'status' => ApprovalRequest::STATUS_REJECTED,
            'decided_by_user_id' => $user->id,
            'decided_at' => now(),
            'decision_note' => $note ? mb_substr(trim($note), 0, 300) : null,
        ]);

        return $approval->refresh();
    }

    private function assertCanDecide(ApprovalRequest $approval, User $user): void
    {
        if (!$user->isMasterAdmin() && !$user->belongsToEmpresa((int) $approval->empresa_id)) {
            throw new InvalidArgumentException('Usuário sem permissão para decidir aprovações desta empresa.');
        }
    }
}
