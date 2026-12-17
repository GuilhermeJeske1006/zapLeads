<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\UsesAiBriefing;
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
    use UsesAiBriefing;

    private const ALLOWED_UPLOAD_EXTENSIONS = ['txt', 'md', 'csv', 'json'];
    private const MAX_UPLOAD_KB = 512;

    #[Locked]
    public Empresa $empresa;

    public ?int $selectedBaseId = null;

    // Create / edit base
    #[Locked]
    public ?int $editingBaseId = null;
    public string $novaBaseNome = '';
    public string $novaBaseDescricao = '';
    public ?int $novaBaseRetencaoDias = null;

    // Ingest document
    public string $docTitulo = '';
    public string $docFonte = '';
    public string $docConteudo = '';
    public $docArquivo = null;
    public string $docTipo = Document::TIPO_GERAL;
    public string $docValidoAte = '';
    public string $docResponsavel = '';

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

    public function generateKnowledgeDraft(): void
    {
        $draft = $this->draftFromBriefing('knowledge');
        if ($draft === null) {
            return;
        }

        $this->novaBaseNome = $draft['name'];
        $this->novaBaseDescricao = $draft['description'];
        $this->feedback = 'Revise o nome e o escopo da base antes de criar.';
    }

    public function editBase(int $baseId): void
    {
        $this->authorizeAdmin();
        $base = KnowledgeBase::where('empresa_id', $this->empresa->id)->findOrFail($baseId);
        $this->editingBaseId = $base->id;
        $this->novaBaseNome = $base->nome;
        $this->novaBaseDescricao = (string) ($base->descricao ?? '');
        $this->novaBaseRetencaoDias = $base->retention_days;
        $this->resetErrorBag();
    }

    public function cancelBaseEdit(): void
    {
        $this->reset('editingBaseId', 'novaBaseNome', 'novaBaseDescricao', 'novaBaseRetencaoDias');
        $this->resetErrorBag();
    }

    /** The AI changes the name and scope of the base open in the form. Nothing is saved until "Salvar". */
    public function reviseBaseWithAi(): void
    {
        $this->authorizeAdmin();
        if (!$this->editingBaseId) {
            return;
        }
        $draft = $this->revisionFromBriefing('knowledge', [
            'name' => $this->novaBaseNome,
            'description' => $this->novaBaseDescricao,
        ]);
        if ($draft === null) {
            return;
        }

        $this->novaBaseNome = $draft['name'];
        $this->novaBaseDescricao = $draft['description'];
        $this->feedback = 'A IA ajustou a base no formulário. Revise e clique em Salvar alterações.';
    }

    public function createBase(): void
    {
        $this->authorizeAdmin();
        if ($this->editingBaseId) {
            $base = KnowledgeBase::where('empresa_id', $this->empresa->id)->findOrFail($this->editingBaseId);
            try {
                $base = app(KnowledgeService::class)->updateBase(
                    $base,
                    $this->novaBaseNome,
                    $this->novaBaseDescricao ?: null,
                    $this->novaBaseRetencaoDias ?: null,
                );
            } catch (InvalidArgumentException $e) {
                $this->addError('novaBaseNome', $e->getMessage());

                return;
            }
            $this->cancelBaseEdit();
            $this->feedback = "Base '{$base->nome}' atualizada. A nova retenção vale para documentos indexados daqui em diante.";

            return;
        }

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

        $titulo = trim($this->docTitulo);
        $fonte = trim($this->docFonte);
        $conteudo = $this->docConteudo;

        if ($this->docArquivo !== null) {
            $ext = strtolower((string) $this->docArquivo->getClientOriginalExtension());
            if (!in_array($ext, self::ALLOWED_UPLOAD_EXTENSIONS, true)) {
                $this->addError('docArquivo', 'Formato não permitido. Envie apenas arquivos .txt, .md, .csv ou .json.');

                return;
            }

            if ((int) $this->docArquivo->getSize() > self::MAX_UPLOAD_KB * 1024) {
                $this->addError('docArquivo', 'Arquivo excede o limite de ' . self::MAX_UPLOAD_KB . ' KB.');

                return;
            }

            $raw = @file_get_contents($this->docArquivo->getRealPath());
            if (!is_string($raw) || str_contains($raw, "\0") || !mb_check_encoding($raw, 'UTF-8') || trim($raw) === '') {
                $this->addError('docArquivo', 'Arquivo precisa conter texto UTF-8 válido e não vazio.');

                return;
            }

            $originalName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename((string) $this->docArquivo->getClientOriginalName()));
            $conteudo = $raw;
            if ($fonte === '' && $originalName) {
                $fonte = $originalName;
            }
            if ($titulo === '' && $originalName) {
                $titulo = pathinfo($originalName, PATHINFO_FILENAME) ?: 'Documento';
            }
        }

        $this->validate([
            'docTipo' => ['required', \Illuminate\Validation\Rule::in(Document::TIPOS)],
            'docValidoAte' => [$this->docTipo === Document::TIPO_PRECO ? 'required' : 'nullable', 'date', 'after:today'],
            'docResponsavel' => ['nullable', 'string', 'max:100'],
        ], [
            'docValidoAte.required' => __('Documento de preço precisa de data de validade.'),
            'docValidoAte.after' => __('A validade precisa ser uma data futura.'),
        ]);

        try {
            $doc = app(KnowledgeService::class)->ingest(
                $base,
                $titulo,
                $conteudo,
                $fonte !== '' ? $fonte : null,
                [
                    'tipo' => $this->docTipo,
                    // Valid through the whole chosen day, in the empresa's timezone.
                    'valido_ate' => $this->docValidoAte !== ''
                        ? \Illuminate\Support\Carbon::parse($this->docValidoAte, $this->empresa->timezone ?: config('app.timezone'))->endOfDay()
                        : null,
                    'responsavel' => trim($this->docResponsavel) ?: null,
                ],
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('docTitulo', $e->getMessage());

            return;
        }

        $this->reset('docTitulo', 'docFonte', 'docConteudo', 'docArquivo', 'docTipo', 'docValidoAte', 'docResponsavel');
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

    public function deleteBase(int $baseId): void
    {
        $this->authorizeAdmin();
        $base = KnowledgeBase::where('empresa_id', $this->empresa->id)->findOrFail($baseId);
        $nome = $base->nome;
        $base->documents()->each(fn (Document $d) => app(KnowledgeService::class)->deleteDocument($d));
        $base->delete();
        if ($this->editingBaseId === $baseId) {
            $this->cancelBaseEdit();
        }
        $this->selectedBaseId = KnowledgeBase::where('empresa_id', $this->empresa->id)->orderBy('id')->value('id');
        $this->resultadosTeste = [];
        $this->feedback = "Base '{$nome}' excluída.";
    }

    public function purgeExpired(): void
    {
        $this->authorizeAdmin();
        $count = app(KnowledgeService::class)->purgeExpired($this->empresa);
        $this->feedback = $count > 0
            ? "{$count} documento(s) expirado(s) removido(s) do índice."
            : 'Nenhum documento expirado encontrado.';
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
