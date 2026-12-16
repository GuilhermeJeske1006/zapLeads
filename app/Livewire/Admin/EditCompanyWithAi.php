<?php

namespace App\Livewire\Admin;

use App\Http\Requests\UpdateEmpresaRequest;
use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\Empresa;
use App\Services\Operations\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EditCompanyWithAi extends Component
{
    use UsesAiBriefing;

    private const LABELS = [
        'nome' => 'Nome',
        'whatsapp' => 'WhatsApp de contato',
        'endereco' => 'Endereço',
        'cidade' => 'Cidade',
        'latitude' => 'Latitude',
        'longitude' => 'Longitude',
        'raio_atendimento' => 'Raio de atendimento (km)',
        'slug' => 'Slug do catálogo público',
        'painel_cor_primaria' => 'Cor primária do painel',
        'painel_cor_fundo' => 'Cor de fundo do painel',
        'painel_fonte' => 'Fonte do painel',
        'nome_vendedor' => 'Nome do vendedor',
        'descricao_empresa' => 'Descrição da empresa',
        'tipo_cliente_alvo' => 'Cliente-alvo',
        'oferta_principal' => 'Oferta principal',
        'problema_que_resolve' => 'Problema que resolve',
        'diferencial' => 'Diferencial',
        'oferta_de_entrada' => 'Oferta de entrada',
        'segmentos_excluidos' => 'Segmentos excluídos',
    ];

    #[Locked]
    public Empresa $empresa;

    #[Locked]
    public array $changes = [];

    #[Locked]
    public array $original = [];

    public string $feedback = '';

    public function generatePreview(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->reset('changes', 'original', 'feedback');
        $current = [];
        foreach (self::LABELS as $field => $label) {
            $current[$field] = $this->value($this->empresa, $field);
        }
        $briefing = $this->aiEditBriefing;
        $draft = $this->revisionFromBriefing('company_settings', $current);
        if ($draft === null) {
            return;
        }
        $this->aiEditBriefing = $briefing;

        $changes = array_filter($draft, fn ($value, $field) => $value !== $current[$field], ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            $this->feedback = 'Nenhuma alteração encontrada. Descreva os dados da empresa que deseja alterar.';

            return;
        }
        if ($this->validateChanges($changes, $this->empresa) === null) {
            return;
        }

        $this->changes = $changes;
        $this->original = array_intersect_key($current, $changes);
    }

    public function discardPreview(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->reset('changes', 'original', 'feedback');
        $this->resetErrorBag('aiEditBriefing');
    }

    public function applyPreview(AuditLogger $audit): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        if ($this->changes === []) {
            return;
        }
        $this->resetErrorBag('aiEditBriefing');

        try {
            $saved = DB::transaction(function () use ($audit): bool {
                $empresa = Empresa::query()->lockForUpdate()->findOrFail($this->empresa->id);
                foreach ($this->original as $field => $value) {
                    if ($this->value($empresa, $field) !== $value) {
                        $this->discardPreview();
                        $this->addError('aiEditBriefing', 'Os dados mudaram desde a prévia. Gere outra prévia para revisar as alterações.');

                        return false;
                    }
                }

                $data = $this->validateChanges($this->changes, $empresa);
                if ($data === null) {
                    return false;
                }

                $empresa->update($data);
                $audit->record(
                    action: 'superadmin.tenant_settings_updated',
                    actor: auth()->user(),
                    empresa: $empresa,
                    targetType: 'empresa',
                    targetId: $empresa->id,
                    context: ['source' => 'ai', 'fields' => array_keys($this->changes)],
                    ipAddress: request()->ip(),
                );

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $this->addError('aiEditBriefing', 'O slug já está em uso. Peça outro slug e gere uma nova prévia.');

            return;
        }

        if ($saved) {
            session()->flash('success', __('messages.empresa_updated'));
            $this->redirectRoute('admin.tenants.studio', ['empresa' => $this->empresa, 'tab' => 'dados']);
        }
    }

    private function validateChanges(array $changes, Empresa $empresa): ?array
    {
        $rules = UpdateEmpresaRequest::settingsRules($empresa->id);
        $validator = Validator::make($changes, [
            ...$rules,
            'endereco' => 'nullable|string|max:255',
            'raio_atendimento' => 'sometimes|required|integer|min:1|max:500',
            'slug' => ['sometimes', 'required', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', ...$rules['slug']],
            'nome_vendedor' => 'nullable|string|max:80',
            'descricao_empresa' => 'nullable|string|max:1000',
            'tipo_cliente_alvo' => 'nullable|string|max:255',
            'oferta_principal' => 'nullable|string|max:255',
            'problema_que_resolve' => 'nullable|string|max:1000',
            'diferencial' => 'nullable|string|max:1000',
            'oferta_de_entrada' => 'nullable|string|max:255',
            'segmentos_excluidos' => 'nullable|string|max:500',
        ], attributes: self::LABELS);
        if ($validator->fails()) {
            $this->addError('aiEditBriefing', $validator->errors()->first());

            return null;
        }

        return $validator->validated();
    }

    private function value(Empresa $empresa, string $field): ?string
    {
        $value = $empresa->getAttribute($field);

        return $value === null ? null : (string) $value;
    }

    public function render()
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);

        return view('livewire.admin.edit-company-with-ai', ['labels' => self::LABELS]);
    }
}
