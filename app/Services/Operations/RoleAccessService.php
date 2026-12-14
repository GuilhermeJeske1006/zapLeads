<?php

namespace App\Services\Operations;

use App\Models\Brand;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;

/**
 * Central RBAC matrix for the four operational roles:
 * - superadmin: global platform (brands, domains, tenants, modules, costs, audit, kill switch,
 *   and exclusive configuration of agents, workflows, integrations/tools, templates/fields, and AI persona per tenant)
 * - brand_admin: ONLY empresas/domains belonging to its explicitly authorized Brand(s)
 * - tenant_admin (owner/admin): knowledge base, team members, company settings, and kill switch of its own Empresa
 * - operator: read-only operational views and day-to-day attendance in its own Empresa
 */
final class RoleAccessService
{
    public function isSuperAdmin(?User $user): bool
    {
        return $user?->isMasterAdmin() ?? false;
    }

    public function canAccessBrandPanel(?User $user, Brand $brand): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isMasterAdmin() || $user->isBrandAdmin($brand);
    }

    public function canAccessTenant(?User $user, Empresa $empresa): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->isMasterAdmin()) {
            return true;
        }
        if ($user->belongsToEmpresa($empresa)) {
            return true;
        }

        return $empresa->brand_id !== null && $user->isBrandAdmin((int) $empresa->brand_id);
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
        if ($empresa->brand_id !== null && $user->isBrandAdmin((int) $empresa->brand_id)) {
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
