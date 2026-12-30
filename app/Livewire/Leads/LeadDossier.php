<?php

namespace App\Livewire\Leads;

use App\Models\CustomFieldDefinition;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Prospecting\LeadQuality;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\Templates\CustomFieldService;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Side panel with everything known about a lead: score and why, decision maker, contacts and where
 * each came from, signals, the suggested messages and what happened so far. Opened from any list
 * with the "open-lead-dossier" event; actions tell the lists with "lead-updated".
 */
class LeadDossier extends Component
{
    #[Locked]
    public Empresa $empresa;

    public string $permissionSource = 'written_request';
    public string $permissionEvidence = '';
    /** @var list<string> */
    public array $permissionPurposes = ['prospecting'];
    public string $permissionText = '';
    public string $permissionTextVersion = '';
    public string $interestEvidence = '';
    /** @var array<string, mixed> */
    public array $customFieldValues = [];

    public function registrarPermissao(): void
    {
        $this->validate([
            'permissionSource' => ['required', \Illuminate\Validation\Rule::in(\App\Models\ContactPermission::MANUAL_SOURCES)],
            'permissionEvidence' => 'required|string|min:10|max:2000',
            'permissionPurposes' => 'required|array|min:1',
            'permissionPurposes.*' => [\Illuminate\Validation\Rule::in(\App\Models\ContactPermission::COMMERCIAL_PURPOSES)],
            'permissionText' => 'nullable|string|max:4000',
            'permissionTextVersion' => 'nullable|string|max:30',
        ]);
        $lead = $this->lead();
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, $lead->telefone_e164 ?? '',
            $this->permissionSource, $this->permissionEvidence, auth()->id(), purposes: $this->permissionPurposes,
            terms: ['texto_aceito' => $this->permissionText, 'versao_texto' => $this->permissionTextVersion]);
        $this->reset('permissionEvidence', 'permissionText', 'permissionTextVersion');
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('prospecting.permission_saved'));
    }

    public function revogarPermissao(): void
    {
        $lead = $this->lead();
        app(\App\Services\Prospecting\ContactPermissionService::class)->revoke($this->empresa->id, $lead->telefone_e164 ?? '', \App\Models\ContactPermission::COMMERCIAL_PURPOSES);
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('prospecting.permission_revoked'));
    }

    public function registrarInteresse(): void
    {
        $this->validate(['interestEvidence' => 'required|string|min:10|max:2000']);
        \App\Models\LeadMilestone::record($this->lead(), 'interesse', evidence: $this->interestEvidence, actorId: auth()->id());
        $this->interestEvidence = '';
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('prospecting.interest_saved'));
    }

    #[Locked]
    public ?int $leadId = null;

    #[On('open-lead-dossier')]
    public function abrir(int $id): void
    {
        // Only the empresa's own leads: the id comes from the browser.
        $this->leadId = $this->empresa->leads()->whereKey($id)->value('id');
        $this->reset('permissionEvidence', 'interestEvidence');
        $this->customFieldValues = $this->leadId
            ? app(CustomFieldService::class)->allFor($this->empresa, 'lead', $this->leadId)
            : [];
        $this->resetValidation();
    }

    public function saveCustomFields(): void
    {
        $lead = $this->lead();
        $defs = CustomFieldDefinition::where('empresa_id', $this->empresa->id)
            ->where('entity_type', 'lead')
            ->where('ativo', true)
            ->get();

        $service = app(CustomFieldService::class);
        try {
            foreach ($defs as $def) {
                $raw = $this->customFieldValues[$def->key] ?? null;
                $typed = match (true) {
                    $def->field_type === 'boolean' => (bool) $raw,
                    $raw === '' || $raw === null => null,
                    $def->field_type === 'integer' => (int) $raw,
                    $def->field_type === 'number' => (float) $raw,
                    default => (string) $raw,
                };
                $service->set($this->empresa, 'lead', $lead->id, $def->key, $typed);
            }
        } catch (InvalidArgumentException $e) {
            $this->addError('customFieldValues', $e->getMessage());

            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Campos personalizados salvos.');
    }

    public function fechar(): void
    {
        $this->leadId = null;
    }

    public function gerarAbordagem(): void
    {
        try {
            app(OutreachService::class)->request($this->lead(), manual: true);
        } catch (OutreachException $e) {
            $this->dispatch('toast', type: 'error', message: __($e->messageKey()));
            return;
        }

        $this->dispatch('outreach-requested');
        $this->dispatch('lead-updated');
    }

    public function escolherVariante(string $angulo): void
    {
        if ($draft = $this->pendingDraft($this->lead())) {
            app(OutreachService::class)->chooseVariant($draft, $angulo);
            $this->dispatch('outreach-requested');
        }
    }

    public function buscarContatos(): void
    {
        $lead = $this->lead();

        if (!app(LeadEnrichmentService::class)->queue($lead)) {
            return;
        }
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('messages.enrichment_queued', ['nome' => $lead->nome]));
    }

    /** "Escolher empresa": one of the lead's own CNPJ candidates (the value comes from the browser). */
    public function escolherEmpresa(string $cnpj): void
    {
        $lead = $this->lead();
        if (!in_array($cnpj, array_column($lead->cnpj_candidatos ?? [], 'cnpj'), true)) {
            return;
        }

        app(LeadEnrichmentService::class)->chooseCompany($lead, $cnpj);
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('messages.company_chosen'));
    }

    /** "Nenhuma destas": the lead isn't any of the candidates; the search won't suggest them again. */
    public function nenhumaEmpresa(): void
    {
        $lead = $this->lead();
        if ($lead->cnpj_match_status !== 'ambiguo') {
            return;
        }

        app(LeadEnrichmentService::class)->chooseCompany($lead, null);
        $this->dispatch('lead-updated');
    }

    /** "Ele respondeu": the lead answered a message the system didn't see. */
    public function registrarResposta(): void
    {
        app(OutreachService::class)->registerReply($this->lead());
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('messages.reply_registered'));
    }

    public function alterarStatus(string $status): void
    {
        app(OutreachService::class)->setStatus($this->lead(), $status);
        $this->dispatch('lead-updated');
        $this->dispatch('toast', type: 'success', message: __('messages.status_updated'));
    }

    private function lead(): Lead
    {
        return $this->empresa->leads()->findOrFail($this->leadId);
    }

    private function pendingDraft(Lead $lead): ?OutreachDraft
    {
        return $this->empresa->outreachDrafts()
            ->where('lead_id', $lead->id)
            ->whereIn('status', OutreachDraft::PENDING)
            ->latest('id')
            ->first();
    }

    /**
     * The empresa's other leads of the same owner: the same company, one of the owner's other
     * companies, or a lead whose other companies include this one.
     *
     * @return Collection<int, Lead>
     */
    private function sameOwnerLeads(Lead $lead): Collection
    {
        if (!$lead->cnpj) {
            return collect();
        }

        $basicos = collect([$lead->cnpj, ...array_column($lead->dossie['outras_empresas'] ?? [], 'cnpj')])
            ->map(fn (string $cnpj) => substr($cnpj, 0, 8))->unique();

        return $this->empresa->leads()->whereKeyNot($lead->id)
            ->where(fn ($q) => $basicos->each(fn (string $basico) => $q->orWhere('cnpj', 'like', $basico . '%')))
            ->limit(10)->get(['id', 'nome', 'status']);
    }

    /**
     * What happened to the lead, oldest first.
     *
     * @return Collection<int, array{when: \Carbon\CarbonInterface, text: string}>
     */
    private function timeline(Lead $lead): Collection
    {
        $events = collect([[
            'when' => $lead->created_at,
            'text' => match (true) {
                $lead->source === 'internal'         => __('messages.timeline_from_catalog'),
                $lead->prospectingSearch !== null    => __('messages.timeline_found', ['busca' => $lead->prospectingSearch->tipo_cliente]),
                $lead->source === 'internet'         => __('messages.timeline_found_generic'),
                default                              => __('messages.timeline_added'),
            },
        ]]);

        if ($lead->enriched_at) {
            $events->push(['when' => $lead->enriched_at, 'text' => __('messages.timeline_enriched')]);
        }

        foreach ($lead->outreachAttempts as $attempt) {
            $events->push([
                'when' => $attempt->created_at,
                'text' => __($attempt->etapa > 0 ? 'messages.timeline_follow_up' : 'messages.timeline_approached', [
                    'canal' => __('messages.timeline_channel_' . $attempt->canal),
                    'etapa' => $attempt->etapa,
                ]),
            ]);

            if ($attempt->responded_at) {
                $events->push(['when' => $attempt->responded_at, 'text' => __('messages.timeline_replied')]);
            }
        }

        if ($lead->opted_out_at) {
            $events->push(['when' => $lead->opted_out_at, 'text' => __('messages.timeline_opted_out')]);
        }

        return $events->filter(fn (array $event) => $event['when'] !== null)->sortBy('when')->values();
    }

    public function render()
    {
        $lead = $this->leadId
            ? $this->empresa->leads()
                ->with(['prospectingSearch:id,tipo_cliente', 'outreachAttempts' => fn ($q) => $q->orderBy('id')])
                ->find($this->leadId)
            : null;

        if (!$lead) {
            return view('livewire.leads.lead-dossier', ['lead' => null]);
        }

        $draft = $this->pendingDraft($lead);

        return view('livewire.leads.lead-dossier', [
            'lead'      => $lead,
            'blockedPhones' => LeadQuality::blockedPhones($this->empresa->id),
            'contatos'  => $lead->contacts()->orderByDesc('is_primary')->orderByDesc('confianca')->get(),
            'socios'    => $lead->socios()->orderByRaw("tipo = 'pj'")->orderBy('id')->get(),
            'mesmoDono' => $this->sameOwnerLeads($lead),
            'draft'     => $draft,
            'timeline'  => $this->timeline($lead),
            'waitingReply' => $lead->outreachAttempts->whereNull('responded_at')->isNotEmpty(),
            // Follows a contact lookup or a message being written in the background.
            'busy'      => in_array($lead->enrichment_status, ['pending', 'running'], true) || $draft?->status === 'generating',
            'customFieldDefs' => CustomFieldDefinition::where('empresa_id', $this->empresa->id)
                ->where('entity_type', 'lead')
                ->where('ativo', true)
                ->orderBy('id')
                ->get(),
        ]);
    }
}
