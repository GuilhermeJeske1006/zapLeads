<?php

namespace App\Http\Requests;

use App\Models\Empresa;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmpresaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return !$this->routeIs('admin.tenants.update') || $this->user()?->isMasterAdmin();
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('anthropic_api_key')) {
            $trimmed = trim((string) $this->input('anthropic_api_key'));
            $this->merge(['anthropic_api_key' => $trimmed !== '' ? $trimmed : null]);
        }
    }

    public function rules(): array
    {
        $contactPresence = $this->routeIs('admin.tenants.update') ? 'nullable' : 'required';
        $empresaId = $this->route('empresa')?->id ?? app(TenantContext::class)->id() ?? $this->user()?->resolvedEmpresa()?->id;

        return [
            ...self::settingsRules($empresaId, $contactPresence),
            'logo' => 'nullable|image|mimes:jpeg,png,webp|max:2048',
            'anthropic_api_key' => ['nullable', 'string', 'max:255', 'regex:' . AnthropicKeyResolver::KEY_PATTERN],
            'clear_anthropic_api_key' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'anthropic_api_key.regex' => __('messages.anthropic_key_invalid_format'),
        ];
    }

    public static function settingsRules(?int $empresaId, string $contactPresence = 'nullable'): array
    {
        return [
            'nome' => 'nullable|string|max:255',
            'whatsapp' => "{$contactPresence}|string|max:20",
            'endereco' => 'nullable|string|max:500',
            'razao_social' => 'nullable|string|max:255',
            'cnpj' => 'nullable|string|max:20',
            'email_privacidade' => 'nullable|email|max:255',
            'url_privacidade' => 'nullable|url:http,https|max:255',
            'cidade' => "{$contactPresence}|string|max:100",
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'raio_atendimento' => 'nullable|integer|min:1|max:500',
            'slug' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('empresas', 'slug')->ignore($empresaId),
            ],
            'painel_cor_primaria' => ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'painel_cor_fundo' => ['nullable', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'painel_fonte' => ['nullable', 'string', Rule::in(array_keys(Empresa::PANEL_FONTS))],
        ];
    }
}

