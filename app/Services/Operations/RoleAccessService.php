<?php

namespace App\Services\Operations;

use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;

/**
 * Central RBAC matrix for the three operational roles:
 * - superadmin: global platform (tenants, modules, costs, audit, kill switch)
 * - tenant_admin (owner/admin): knowledge base, team members, company settings, and kill switch of its own Empresa
 * - operator: read-only operational views and day-to-day attendance in its own Empresa
 */
final class RoleAccessService
{
    public function isSuperAdmin(?User $user): bool
    {
        return $user?->isMasterAdmin() ?? false;
    }

    public function canAccessTenant(?User $user, Empresa $empresa): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->isMasterAdmin()) {
            return true;
        }

        return $user->belongsToEmpresa($empresa);
    }

    /** Administrative tenant actions (knowledge base, members, company operations, tenant kill switch). */
    public function canAdminTenant(?User $user, Empresa $empresa): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->isMasterAdmin()) {
            return true;
        }

        return in_array($user->roleIn($empresa), [EmpresaUser::ROLE_OWNER, EmpresaUser::ROLE_ADMIN], true);
    }

    /** Operational read/attendance access (includes operator role). */
    public function canOperateTenant(?User $user, Empresa $empresa): bool
    {
        return $this->canAccessTenant($user, $empresa);
    }
}
