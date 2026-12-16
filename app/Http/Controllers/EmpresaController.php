<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateEmpresaRequest;
use App\Models\Empresa;
use App\Services\Operations\AuditLogger;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

class EmpresaController extends Controller
{
    use AuthorizesRequests;

    public function edit(): View|RedirectResponse
    {
        $empresa = $this->resolveTenantEmpresa();
        if (!$empresa) {
            return redirect()->route('admin.operations.index');
        }

        return view('empresa.edit', compact('empresa'));
    }

    public function update(UpdateEmpresaRequest $request): RedirectResponse
    {
        $empresa = $this->resolveTenantEmpresa();
        if (!$empresa) {
            return redirect()->route('admin.operations.index');
        }
        $this->saveSettings($request, $empresa);

        return redirect()->route('empresa.edit')->with('success', __('messages.empresa_updated'));
    }

    public function updateFromAdmin(UpdateEmpresaRequest $request, Empresa $empresa, AuditLogger $audit): RedirectResponse
    {
        $this->saveSettings($request, $empresa);
        $audit->record(
            action: 'superadmin.tenant_settings_updated',
            actor: $request->user(),
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
            ipAddress: $request->ip(),
        );

        return redirect()->route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados'])
            ->with('success', __('messages.empresa_updated'));
    }

    private function saveSettings(UpdateEmpresaRequest $request, Empresa $empresa): void
    {
        $data = $request->validated();

        // The slug is the public catalog URL: forms that don't send it (AI persona) must not change it.
        $data['slug'] = $data['slug'] ?? $empresa->slug ?? Str::slug($data['nome'] ?? $empresa->nome ?? 'empresa') . '-' . Str::random(4);

        if ($request->hasFile('logo')) {
            $data['logo'] = $request->file('logo')->store('empresas', 'public');
        }

        // Preserve existing encrypted API key unless explicitly updated or cleared.
        if ($request->boolean('clear_anthropic_api_key')) {
            $data['anthropic_api_key'] = null;
        } elseif (isset($data['anthropic_api_key']) && trim((string) $data['anthropic_api_key']) !== '') {
            $data['anthropic_api_key'] = trim((string) $data['anthropic_api_key']);
        } else {
            unset($data['anthropic_api_key']);
        }
        unset($data['clear_anthropic_api_key']);

        $empresa->update($data);
    }
}

