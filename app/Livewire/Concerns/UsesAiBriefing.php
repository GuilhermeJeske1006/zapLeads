<?php

namespace App\Livewire\Concerns;

use App\Services\Admin\AiAutoSetupService;
use App\Services\Admin\StudioDraftGenerator;
use App\Services\Costs\UsageMeter;
use InvalidArgumentException;
use Livewire\WithFileUploads;

trait UsesAiBriefing
{
    use WithFileUploads;

    public string $aiBriefing = '';
    public $aiAudio = null;

    public function updatedAiAudio(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
        $this->resetErrorBag('aiBriefing');
        try {
            $this->validateOnly('aiAudio', ['aiAudio' => 'required|file|max:15360']);
            $text = app(UsageMeter::class)->within(
                ['empresa_id' => $this->empresa->id],
                fn () => app(AiAutoSetupService::class)->transcribeAudio($this->aiAudio),
            );
            $this->aiBriefing = mb_substr(trim(trim($this->aiBriefing) . "\n" . $text), 0, 4000);
            $this->feedback = 'Áudio transcrito. Revise o texto e gere a prévia.';
        } catch (InvalidArgumentException $e) {
            $this->addError('aiBriefing', $e->getMessage());
        } finally {
            $this->reset('aiAudio');
        }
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
}
