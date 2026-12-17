<?php

namespace App\Livewire\Admin;

use App\Http\Requests\UpdateEmpresaRequest;
use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\Empresa;
use App\Services\Admin\StudioDraftGenerator;
use App\Services\Admin\StudioRevision;
use App\Services\Operations\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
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

    /** Workflow and agent previews (StudioRevision::draft). */
    #[Locked]
    public array $drafts = [];

    /** Items of the plan not drafted yet: one request each, so none runs into a timeout. */
    #[Locked]
    public array $pending = [];

    #[Locked]
    public array $notes = [];

    #[Locked]
    public string $request = '';

    public string $feedback = '';

    public function generatePreview(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->discardPreview();
        set_time_limit(180);
        $current = [];
        foreach (self::LABELS as $field => $label) {
            $current[$field] = $this->value($this->empresa, $field);
        }

        try {
            $plan = app(StudioDraftGenerator::class)->plan($this->empresa, $this->aiEditBriefing, $current);
        } catch (InvalidArgumentException $e) {
            $this->addError('aiEditBriefing', $e->getMessage());

            return;
        }

        $changes = array_filter($plan['changes'], fn ($value, $field) => $value !== $current[$field], ARRAY_FILTER_USE_BOTH);
        if ($changes !== [] && $this->validateChanges($changes, $this->empresa) === null) {
            return;
        }
        if ($plan['fora_do_escopo'] !== '') {
            $this->notes[] = 'Fora desta caixa: '.$plan['fora_do_escopo'];
        }

        $this->changes = $changes;
        $this->original = array_intersect_key($current, $changes);
        $this->pending = $plan['itens'];
        $this->request = trim($this->aiEditBriefing);

        if ($this->pending !== []) {
            $this->js('$wire.generateNext()');
        } elseif ($this->changes === []) {
            $this->addError('aiEditBriefing', 'Nenhuma alteração encontrada. Diga o que mudar nos dados da empresa, em um fluxo ou em um agente.');
        }
    }

    public function generateNext(StudioRevision $revision): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        if ($this->pending === []) {
            return;
        }
        set_time_limit(180);
        $item = array_shift($this->pending);

        try {
            $draft = $revision->draft($this->empresa, $item, $this->request);
            if ($draft === null) {
                $this->notes[] = "{$item['titulo']}: a IA não propôs mudança.";
            } else {
                $this->drafts[] = $draft;
            }
        } catch (InvalidArgumentException $e) {
            $this->notes[] = "{$item['titulo']}: {$e->getMessage()}";
        }

        if ($this->pending !== []) {
            $this->js('$wire.generateNext()');
        } elseif ($this->changes === [] && $this->drafts === []) {
            $this->addError('aiEditBriefing', 'Nenhuma alteração gerada. Veja os avisos abaixo.');
        }
    }

    public function discardPreview(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->reset('changes', 'original', 'drafts', 'pending', 'notes', 'request', 'feedback');
        $this->resetErrorBag('aiEditBriefing');
    }

    /** Company data applies at once; workflows and agents are saved as drafts. */
    public function applyPreview(AuditLogger $audit, StudioRevision $revision): void
    {
        $this->apply($audit, $revision, publish: false);
    }

    public function applyAndPublish(AuditLogger $audit, StudioRevision $revision): void
    {
        $this->apply($audit, $revision, publish: true);
    }

    private function apply(AuditLogger $audit, StudioRevision $revision, bool $publish): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        if ($this->pending !== [] || ($this->changes === [] && $this->drafts === [])) {
            return;
        }
        $this->resetErrorBag('aiEditBriefing');

        try {
            $saved = DB::transaction(function () use ($audit, $revision, $publish): bool {
                $empresa = Empresa::query()->lockForUpdate()->findOrFail($this->empresa->id);
                $stale = collect($this->original)->contains(fn ($value, $field) => $this->value($empresa, $field) !== $value)
                    || collect($this->drafts)->contains(fn ($d) => $revision->fingerprint($empresa, $d['tipo'], $d['id']) !== $d['base']);
                if ($stale) {
                    $this->discardPreview();
                    $this->addError('aiEditBriefing', 'Os dados mudaram desde a prévia. Gere outra prévia para revisar as alterações.');

                    return false;
                }

                if ($this->changes !== []) {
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
                }

                foreach ($this->drafts as $draft) {
                    $revision->apply($empresa, $draft, $publish, auth()->user(), request()->ip());
                }

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $this->addError('aiEditBriefing', 'O slug já está em uso. Peça outro slug e gere uma nova prévia.');

            return;
        } catch (InvalidArgumentException $e) {
            $this->addError('aiEditBriefing', 'Nada foi salvo: '.$e->getMessage());

            return;
        }

        if ($saved) {
            session()->flash('success', match (true) {
                $this->drafts === [] => __('messages.empresa_updated'),
                $publish => 'Alterações aplicadas e publicadas.',
                default => 'Alterações salvas. Fluxos e agentes ficaram em rascunho: publique nas abas quando quiser.',
            });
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
            'tipo_cliente_alvo' => 'nullable|string|max:818',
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
