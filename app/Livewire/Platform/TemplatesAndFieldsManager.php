<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\CustomFieldDefinition;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\SolutionTemplate;
use App\Models\User;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Templates\CustomFieldService;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Superadmin Livewire management for commercial solution templates (clone into current tenant or
 * provision a new independent tenant without code/deploy) and typed custom field definitions.
 */
class TemplatesAndFieldsManager extends Component
{
    use UsesAiBriefing;

    #[Locked]
    public Empresa $empresa;

    // Provision new tenant form
    public string $templateSlug = 'atendimento';
    public string $novaEmpresaNome = '';
    public string $ownerEmail = '';
    public bool $criarBaseConhecimento = true;

    // Custom field form
    public string $entityType = 'lead';
    public string $fieldKey = '';
    public string $fieldLabel = '';
    public string $fieldType = 'string';
    public string $optionsCsv = '';
    public bool $fieldRequired = false;

    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->authorizeSuperAdmin();
        $this->empresa = $empresa;
        app(TemplateCatalog::class)->syncDefaults();
    }

    public function applyTemplate(string $slug): void
    {
        $this->authorizeAdmin();

        try {
            $summary = app(TenantProvisioner::class)->applyToExistingTenant($this->empresa, $slug);
        } catch (InvalidArgumentException $e) {
            $this->addError('templateSlug', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'template.applied',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'solution_template',
            context: array_merge(['slug' => $slug], $summary),
        );

        $this->feedback = sprintf(
            "Template '%s' aplicado sem sobrescrever customizações (%d campo(s), agente: %s, workflow: %s).",
            $slug,
            $summary['fields_created'],
            $summary['agent_created'] ? 'criado em rascunho' : 'mantido',
            $summary['workflow_created'] ? 'criado em rascunho' : 'mantido',
        );
    }

    public function provisionTenant(): void
    {
        $this->authorizeSuperAdmin();
        $this->validate([
            'templateSlug' => 'required|string|max:60',
            'novaEmpresaNome' => 'required|string|min:2|max:120',
            'ownerEmail' => 'required|email',
        ]);

        $owner = User::where('email', strtolower(trim($this->ownerEmail)))->first();
        if (!$owner) {
            $this->addError('ownerEmail', 'Usuário proprietário não encontrado.');

            return;
        }

        try {
            $result = app(TenantProvisioner::class)->provisionFromTemplate(
                $owner,
                $this->templateSlug,
                [
                    'empresa_nome' => $this->novaEmpresaNome,
                    'create_knowledge_base' => $this->criarBaseConhecimento,
                ],
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('novaEmpresaNome', $e->getMessage());

            return;
        }

        $created = $result['empresa'];
        $actor = auth()->user();
        if ($actor && (int) $actor->id !== (int) $owner->id) {
            EmpresaUser::firstOrCreate(
                ['empresa_id' => $created->id, 'user_id' => $actor->id],
                ['role' => EmpresaUser::ROLE_ADMIN],
            );
        }

        app(AuditLogger::class)->record(
            action: 'tenant.provisioned_from_template',
            actor: $actor,
            empresa: $created,
            targetType: 'empresa',
            targetId: $created->id,
            context: ['template' => $this->templateSlug, 'owner_id' => $owner->id],
        );

        $this->reset('novaEmpresaNome', 'ownerEmail');
        $this->feedback = "Empresa '{$created->nome}' provisionada a partir do template '{$this->templateSlug}'. Use o seletor de empresa na barra lateral para alternar.";
    }

    public function generateFieldDraft(): void
    {
        $draft = $this->draftFromBriefing('field');
        if ($draft === null) {
            return;
        }

        $this->entityType = $draft['entity'];
        $this->fieldKey = $draft['key'];
        $this->fieldLabel = $draft['label'];
        $this->fieldType = $draft['type'];
        $this->optionsCsv = $draft['options_csv'];
        $this->fieldRequired = $draft['required'];
        $this->feedback = 'Prévia preenchida. Revise as opções antes de salvar o campo.';
    }

    public function saveCustomField(): void
    {
        $this->authorizeAdmin();
        $this->validate([
            'entityType' => 'required|in:' . implode(',', CustomFieldDefinition::ENTITIES),
            'fieldKey' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,63}$/'],
            'fieldLabel' => 'required|string|max:100',
            'fieldType' => 'required|in:' . implode(',', CustomFieldDefinition::TYPES),
        ]);

        $options = null;
        if ($this->fieldType === 'enum') {
            $options = array_values(array_filter(array_map('trim', explode(',', $this->optionsCsv)), fn ($v) => $v !== ''));
        }

        try {
            $def = app(CustomFieldService::class)->define(
                $this->empresa,
                $this->entityType,
                $this->fieldKey,
                $this->fieldLabel,
                $this->fieldType,
                $options,
                $this->fieldRequired,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('fieldKey', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'custom_field.defined',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'custom_field_definition',
            targetId: $def->id,
            context: ['entity_type' => $def->entity_type, 'key' => $def->key, 'field_type' => $def->field_type],
        );

        $this->reset('fieldKey', 'fieldLabel', 'optionsCsv', 'fieldRequired');
        $this->fieldType = 'string';
        $this->feedback = "Campo personalizado '{$def->entity_type}.{$def->key}' salvo.";
    }

    public function toggleField(int $fieldId): void
    {
        $this->authorizeAdmin();
        $def = CustomFieldDefinition::where('empresa_id', $this->empresa->id)->find($fieldId);
        abort_if(!$def, 404);
        $def->update(['ativo' => !$def->ativo]);

        app(AuditLogger::class)->record(
            action: $def->ativo ? 'custom_field.enabled' : 'custom_field.disabled',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'custom_field_definition',
            targetId: $def->id,
        );

        $this->feedback = $def->ativo ? "Campo '{$def->key}' ativado." : "Campo '{$def->key}' desativado.";
    }

    private function authorizeAdmin(): void
    {
        $this->authorizeSuperAdmin();
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->isSuperAdmin(auth()->user()), 403);
    }

    public function render()
    {
        $this->authorizeSuperAdmin();

        return view('livewire.platform.templates-and-fields-manager', [
            'canAdmin' => true,
            'isSuperAdmin' => true,
            'templates' => SolutionTemplate::where('ativo', true)->orderBy('id')->get(),
            'fields' => CustomFieldDefinition::where('empresa_id', $this->empresa->id)
                ->orderBy('entity_type')
                ->orderBy('key')
                ->get(),
            'entityTypes' => CustomFieldDefinition::ENTITIES,
            'fieldTypes' => CustomFieldDefinition::TYPES,
        ]);
    }
}
