<?php

namespace App\Livewire\Platform;

use App\Models\Document;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\RoleAccessService;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Tenant Livewire CRUD for isolated knowledge bases: create bases, ingest/reindex/delete documents,
 * purge expired docs, and run pre-filtered retrieval tests.
 */
class KnowledgeManager extends Component
{
    #[Locked]
    public Empresa $empresa;

    public ?int $selectedBaseId = null;

    // Create base
    public string $novaBaseNome = '';
    public string $novaBaseDescricao = '';
    public ?int $novaBaseRetencaoDias = null;

    // Ingest document
    public string $docTitulo = '';
    public string $docFonte = '';
    public string $docConteudo = '';

    // Search test
    public string $consultaTeste = '';
    /** @var list<array<string, mixed>> */
    public array $resultadosTeste = [];

    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->empresa = $empresa;
        $first = KnowledgeBase::where('empresa_id', $this->empresa->id)->orderBy('id')->first();
        $this->selectedBaseId = $first?->id;
    }

    public function selectBase(int $baseId): void
    {
        $base = KnowledgeBase::where('empresa_id', $this->empresa->id)->findOrFail($baseId);
        $this->selectedBaseId = $base->id;
        $this->resultadosTeste = [];
    }

    public function createBase(): void
    {
        $this->authorizeAdmin();
        try {
            $base = app(KnowledgeService::class)->createBase(
                $this->empresa,
                $this->novaBaseNome,
                $this->novaBaseDescricao ?: null,
                $this->novaBaseRetencaoDias ?: null,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('novaBaseNome', $e->getMessage());

            return;
        }

        $this->reset('novaBaseNome', 'novaBaseDescricao', 'novaBaseRetencaoDias');
        $this->selectedBaseId = $base->id;
        $this->feedback = "Base '{$base->nome}' criada.";
    }

    public function ingestDocument(): void
    {
        $this->authorizeAdmin();
        $base = $this->selectedBase();
        if (!$base) {
            return;
        }

        try {
            $doc = app(KnowledgeService::class)->ingest(
                $base,
                $this->docTitulo,
                $this->docConteudo,
                $this->docFonte ?: null,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('docTitulo', $e->getMessage());

            return;
        }

        $this->reset('docTitulo', 'docFonte', 'docConteudo');
        $this->feedback = "Documento '{$doc->titulo}' indexado ({$doc->chunks()->count()} chunks).";
    }

    public function reindexDocument(int $docId): void
    {
        $this->authorizeAdmin();
        $doc = Document::where('empresa_id', $this->empresa->id)->findOrFail($docId);
        app(KnowledgeService::class)->reindex($doc);
        $this->feedback = "Documento '{$doc->titulo}' reindexado.";
    }

    public function deleteDocument(int $docId): void
    {
        $this->authorizeAdmin();
        $doc = Document::where('empresa_id', $this->empresa->id)->findOrFail($docId);
        app(KnowledgeService::class)->deleteDocument($doc);
        $this->feedback = "Documento '{$doc->titulo}' removido do índice.";
    }

    public function testSearch(): void
    {
        if (!$this->selectedBaseId || trim($this->consultaTeste) === '') {
            $this->resultadosTeste = [];

            return;
        }

        $this->resultadosTeste = app(KnowledgeService::class)->search(
            $this->empresa,
            $this->consultaTeste,
            [$this->selectedBaseId],
            limit: 4,
        );
    }

    private function selectedBase(): ?KnowledgeBase
    {
        return $this->selectedBaseId
            ? KnowledgeBase::where('empresa_id', $this->empresa->id)->find($this->selectedBaseId)
            : null;
    }

    private function authorizeAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa), 403);
    }

    public function render()
    {
        $bases = KnowledgeBase::where('empresa_id', $this->empresa->id)->orderBy('id')->get();
        $selected = $this->selectedBase();

        return view('livewire.platform.knowledge-manager', [
            'canAdmin' => app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa),
            'bases' => $bases,
            'selected' => $selected,
            'documents' => $selected
                ? $selected->documents()->where('status', '!=', Document::STATUS_DELETED)->latest('id')->get()
                : collect(),
        ]);
    }
}
