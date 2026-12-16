<?php

namespace App\Http\Requests;

use App\Models\Empresa;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmpresaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return !$this->routeIs('admin.tenants.update') || $this->user()?->isMasterAdmin();
    }

    public function rules(): array
    {
        $contactPresence = $this->routeIs('admin.tenants.update') ? 'nullable' : 'required';

        return [
            'nome' => 'nullable|string|max:255',
            'whatsapp' => "{$contactPresence}|string|max:20",
            'endereco' => "{$contactPresence}|string|max:500",
            'cidade' => "{$contactPresence}|string|max:100",
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'raio_atendimento' => 'nullable|integer|min:1|max:500',
            'slug' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('empresas', 'slug')->ignore(
                    $this->route('empresa')?->id ?? app(TenantContext::class)->id() ?? $this->user()?->resolvedEmpresa()?->id
                ),
            ],
            'logo' => 'nullable|image|mimes:jpeg,png,webp|max:2048',
            'painel_cor_primaria' => ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'painel_cor_fundo' => ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'painel_fonte' => ['nullable', 'string', Rule::in(array_keys(Empresa::PANEL_FONTS))],
            'anthropic_api_key' => ['nullable', 'string', 'max:255'],
            'clear_anthropic_api_key' => ['nullable', 'boolean'],
        ];
    }
}

