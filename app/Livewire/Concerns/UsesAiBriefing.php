<?php

namespace App\Livewire\Concerns;

use App\Services\Admin\AiAutoSetupService;
use App\Services\Admin\StudioDraftGenerator;
use App\Services\Costs\UsageMeter;
use InvalidArgumentException;
use Livewire\WithFileUploads;

/**
 * Superadmin AI previews in the studio. `aiBriefing` describes something new (create);
 * `aiEditBriefing` describes a change to the record open in the editor (edit). Both only
 * fill the form: nothing is saved until the person reviews it and clicks save.
 */
trait UsesAiBriefing
{
    use WithFileUploads;

    public string $aiBriefing = '';
    public $aiAudio = null;

    public string $aiEditBriefing = '';
    public $aiEditAudio = null;

    public function updatedAiAudio(): void
    {
        $this->appendTranscript('aiAudio', 'aiBriefing');
    }

    public function updatedAiEditAudio(): void
    {
        $this->appendTranscript('aiEditAudio', 'aiEditBriefing');
    }

    protected function draftFromBriefing(string $kind): ?array
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->resetErrorBag('aiBriefing');
        try {
            return app(StudioDraftGenerator::class)->generate($this->empresa, $kind, $this->aiBriefing);
        } catch (InvalidArgumentException $e) {
            $this->addError('aiBriefing', $e->getMessage());

            return null;
        }
    }

    /**
     * Asks the AI to change an existing record as `aiEditBriefing` says.
     *
     * @param array<string, mixed> $current the record as the editor shows it (no secrets)
     */
    protected function revisionFromBriefing(string $kind, array $current): ?array
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->resetErrorBag('aiEditBriefing');
        try {
            $draft = app(StudioDraftGenerator::class)->generate($this->empresa, $kind, $this->aiEditBriefing, $current);
        } catch (InvalidArgumentException $e) {
            $this->addError('aiEditBriefing', $e->getMessage());

            return null;
        }
        $this->reset('aiEditBriefing');

        return $draft;
    }

    private function appendTranscript(string $audioProperty, string $textProperty): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->resetErrorBag($textProperty);
        try {
            $this->validateOnly($audioProperty, [$audioProperty => 'required|file|max:15360']);
            $text = app(UsageMeter::class)->within(
                ['empresa_id' => $this->empresa->id],
                fn () => app(AiAutoSetupService::class)->transcribeAudio($this->{$audioProperty}),
            );
            $this->{$textProperty} = mb_substr(trim(trim($this->{$textProperty}) . "\n" . $text), 0, 4000);
            $this->feedback = 'Áudio transcrito. Revise o texto e gere a prévia.';
        } catch (InvalidArgumentException $e) {
            $this->addError($textProperty, $e->getMessage());
        } finally {
            $this->reset($audioProperty);
        }
    }
}
