<?php

namespace App\Livewire\Platform;

use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Tenant RBAC membership manager (owner/admin/operator) with strict backend authorization and audit trail. */
class MembersManager extends Component
{
    #[Locked]
    public Empresa $empresa;

    public string $email = '';
    public string $role = EmpresaUser::ROLE_OPERATOR;
    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->empresa = $empresa;
    }

    public function addMember(): void
    {
        $this->authorizeAdmin();

        $this->validate([
            'email' => 'required|email',
            'role' => 'required|in:' . EmpresaUser::ROLE_ADMIN . ',' . EmpresaUser::ROLE_OPERATOR,
        ]);

        $user = User::where('email', strtolower(trim($this->email)))->first();
        if (!$user) {
            $this->addError('email', 'Usuário não encontrado com este e-mail.');

            return;
        }

        if ((int) $this->empresa->user_id === (int) $user->id) {
            $this->addError('email', 'O proprietário principal já possui papel owner nesta empresa.');

            return;
        }

        EmpresaUser::updateOrCreate(
            ['empresa_id' => $this->empresa->id, 'user_id' => $user->id],
            ['role' => $this->role],
        );

        app(AuditLogger::class)->record(
            action: 'tenancy.member_added',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'user',
            targetId: $user->id,
            context: ['role' => $this->role],
        );

        $this->reset('email');
        $this->role = EmpresaUser::ROLE_OPERATOR;
        $this->feedback = "Membro '{$user->name}' adicionado com papel {$this->role}.";
    }

    public function updateRole(int $membershipId, string $newRole): void
    {
        $this->authorizeAdmin();

        if (!in_array($newRole, [EmpresaUser::ROLE_ADMIN, EmpresaUser::ROLE_OPERATOR], true)) {
            return;
        }

        $membership = EmpresaUser::where('empresa_id', $this->empresa->id)->findOrFail($membershipId);
        if ($membership->role === EmpresaUser::ROLE_OWNER || (int) $membership->user_id === (int) $this->empresa->user_id) {
            $this->addError('email', 'Não é possível rebaixar o proprietário principal.');

            return;
        }

        $membership->update(['role' => $newRole]);

        app(AuditLogger::class)->record(
            action: 'tenancy.member_role_updated',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'user',
            targetId: $membership->user_id,
            context: ['role' => $newRole],
        );

        $this->feedback = "Papel atualizado para {$newRole}.";
    }

    public function removeMember(int $membershipId): void
    {
        $this->authorizeAdmin();

        $membership = EmpresaUser::where('empresa_id', $this->empresa->id)->findOrFail($membershipId);
        if ($membership->role === EmpresaUser::ROLE_OWNER || (int) $membership->user_id === (int) $this->empresa->user_id) {
            $this->addError('email', 'Não é possível remover o proprietário principal.');

            return;
        }

        $removedUserId = (int) $membership->user_id;
        $membership->delete();

        app(AuditLogger::class)->record(
            action: 'tenancy.member_removed',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'user',
            targetId: $removedUserId,
        );

        $this->feedback = 'Membro removido da empresa.';
    }

    private function authorizeAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa), 403);
    }

    public function render()
    {
        return view('livewire.platform.members-manager', [
            'canAdmin' => app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa),
            'owner' => $this->empresa->user,
            'members' => EmpresaUser::where('empresa_id', $this->empresa->id)
                ->with('user:id,name,email')
                ->orderBy('id')
                ->get(),
        ]);
    }
}
