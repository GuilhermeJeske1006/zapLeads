<?php

namespace App\Livewire\Leads;

use App\Models\Empresa;
use App\Models\OutreachDraft;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachScheduler;
use App\Services\Prospecting\OutreachService;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Prospect messages waiting for review (first messages in three angles, and cadence follow-ups):
 * pick and edit, then send through the API or from the user's own WhatsApp.
 */
class OutreachQueue extends Component
{
    #[Locked]
    public Empresa $empresa;

    /** Longer than this is allowed, but the person is asked first and a batch leaves it out. */
    public const RECOMMENDED_LENGTH = 300;

    /** @var array<int, int|string> draft ids ticked for batch approval */
    public array $selecionados = [];

    /** @var array<int, int> drafts opened in the user's own WhatsApp, waiting for "sent" or "not sent" */
    public array $abertos = [];

    #[On('outreach-requested')]
    #[On('lead-updated')]
    public function refresh(): void
    {
        // Re-renders with the new draft.
    }

    public function salvarTexto(int $draftId, string $texto): void
    {
        $draft = $this->draft($draftId);

        if ($draft->status === 'draft') {
            $draft->update(['texto_final' => trim($texto)]);
        }
    }

    public function escolherVariante(int $draftId, string $angulo): void
    {
        app(OutreachService::class)->chooseVariant($this->draft($draftId), $angulo);
    }

    /** The lead answered somewhere the system can't see (e.g. the user's own WhatsApp): the cadence stops. */
    public function respondeu(int $draftId): void
    {
        app(OutreachService::class)->registerReply($this->draft($draftId)->lead);
        $this->dispatch('toast', type: 'success', message: __('messages.reply_registered'));
    }

    public function enviarPelaApi(int $draftId, string $texto): void
    {
        try {
            $draft = app(OutreachService::class)->approve($this->draft($draftId), $texto, manual: true);
        } catch (OutreachException $e) {
            $this->dispatch('toast', type: 'error', message: __($e->messageKey()));
            return;
        }

        $this->dispatch('toast', type: 'success', message: __('messages.outreach_scheduled', ['when' => $this->localTime($draft)]));
    }

    public function aprovarSelecionados(): void
    {
        $outreach = app(OutreachService::class);
        $scheduled = 0;
        $refused = 0;
        $long = 0;

        $drafts = $this->empresa->outreachDrafts()->whereKey($this->selecionados)->whereKeyNot($this->abertos)->where('status', 'draft')->get();
        foreach ($drafts as $draft) {
            if (mb_strlen((string) $draft->texto_final) > self::RECOMMENDED_LENGTH) {
                $long++;
                continue;
            }
            try {
                $outreach->approve($draft, manual: true);
                $scheduled++;
            } catch (OutreachException) {
                $refused++;
            }
        }

        $message = __('messages.outreach_batch_scheduled', ['count' => $scheduled]);
        if ($refused > 0) {
            $message .= ' ' . __('messages.outreach_batch_refused', ['count' => $refused]);
        }
        if ($long > 0) {
            $message .= ' ' . __('messages.outreach_batch_too_long', ['count' => $long]);
        }

        $this->selecionados = [];
        $this->dispatch('toast', type: $scheduled ? 'success' : 'error', message: $message);
    }

    /**
     * The wa.me link was opened: nothing is recorded yet, the card asks whether it was sent. Only
     * "sent" counts, since a record starts the follow-ups.
     */
    public function abriuMeuWhatsApp(int $draftId, string $texto): void
    {
        $this->salvarTexto($draftId, $texto);
        $this->abertos = array_values(array_unique([...$this->abertos, $draftId]));
        $this->desmarcar($draftId);
    }

    /** The message did not leave: the draft stays in the queue as it was. */
    public function naoEnviei(int $draftId): void
    {
        $this->abertos = array_values(array_diff($this->abertos, [$draftId]));
    }

    /** The user confirms they sent it from their own phone. */
    public function enviadoPeloMeuWhatsApp(int $draftId, string $texto): void
    {
        try {
            app(OutreachService::class)->markAssisted($this->draft($draftId), $texto);
        } catch (OutreachException $e) {
            $this->dispatch('toast', type: 'error', message: __($e->messageKey()));
            return;
        }

        $this->naoEnviei($draftId);
        $this->dispatch('toast', type: 'success', message: __('messages.outreach_assisted_recorded'));
    }

    /** Skip, cancel a scheduled send or discard a failed one; the button asks to confirm. */
    public function pular(int $draftId): void
    {
        $draft = $this->draft($draftId);
        $done = match ($draft->status) {
            'approved' => 'outreach_cancelled_toast',
            'failed'   => 'outreach_discarded_toast',
            default    => 'outreach_skipped_toast',
        };
        app(OutreachService::class)->skip($draft);
        $this->naoEnviei($draftId);
        $this->desmarcar($draftId);

        if ($draft->fresh()->status === 'skipped') {
            $this->dispatch('toast', type: 'success', message: __("messages.{$done}"));
        }
    }

    public function tentarDeNovo(int $draftId): void
    {
        $draft = $this->draft($draftId);
        app(OutreachService::class)->retry($draft, manual: true);
        $draft = $draft->fresh();

        $draft->status === 'failed'
            ? $this->dispatch('toast', type: 'error', message: __(OutreachException::messageKeyFor((string) $draft->erro)))
            : $this->dispatch('toast', type: 'success', message: __('messages.outreach_back_to_queue'));
    }

    /** Turning it on asks to confirm on screen: messages leave without anyone reading them first. */
    public function alternarEnvioAutomatico(): void
    {
        $on = !$this->empresa->prospeccao_envio_automatico;
        $this->empresa->update(['prospeccao_envio_automatico' => $on]);
        $this->dispatch('toast', type: 'success', message: __($on ? 'messages.outreach_auto_send_on' : 'messages.outreach_auto_send_off'));
    }

    private function desmarcar(int $draftId): void
    {
        $this->selecionados = array_values(array_diff($this->selecionados, [$draftId, (string) $draftId]));
    }

    /**
     * What the person can do about a blocked draft, by the reason shown (message key).
     *
     * @return list<array{label: string, url: ?string}> a null url opens the lead's dossier
     */
    private function nextSteps(string $reason): array
    {
        $dossier = fn (string $label) => ['label' => __("messages.{$label}"), 'url' => null];
        $link = fn (string $label, string $url) => ['label' => __("messages.{$label}"), 'url' => $url];

        return match ($reason) {
            'prospecting.identity_ambiguous' => [$dossier('next_choose_company')],
            'prospecting.permission_required' => [
                $dossier('next_record_permission'),
                ...($this->empresa->legitimo_interesse_em ? [] : [$link('next_legit_interest', route('piloto.index'))]),
            ],
            'prospecting.contact_stale' => [$dossier('next_revalidate')],
            'messages.whatsapp_channel_required', 'messages.outreach_channel_disconnected', 'messages.outreach_channel_paused',
            'messages.outreach_session_closed', 'messages.outreach_template_incomplete', 'autonomy.channel_unavailable',
            'autonomy.official_channel' => [$link('next_whatsapp', route('empresa.edit') . '#whatsapp')],
            'operations.paused', 'operations.project_operation_blocked' => [$link('next_autopilot', route('piloto.index'))],
            // Nothing to fix: the lead asked to stop, or the number already got its first message.
            'messages.lead_opted_out', 'messages.outreach_duplicate_phone' => [],
            default => [$dossier('next_open_lead')],
        };
    }

    private function draft(int $id): OutreachDraft
    {
        return $this->empresa->outreachDrafts()->findOrFail($id);
    }

    private function localTime(OutreachDraft $draft): string
    {
        return $draft->scheduled_for->setTimezone($this->empresa->timezone ?: config('app.timezone'))->format('d/m H:i');
    }

    public function render()
    {
        $drafts = $this->empresa->outreachDrafts()
            ->with('lead', 'whatsappChannel')
            ->where(fn ($q) => $q
                ->whereIn('status', OutreachDraft::PENDING)
                ->orWhere(fn ($q) => $q->where('status', 'failed')->where('updated_at', '>=', now()->subWeek())))
            ->orderBy('id')
            ->limit(50)
            ->get();

        $outreach = app(OutreachService::class);
        $pending = $drafts->where('status', 'draft');
        $plans = $pending->mapWithKeys(fn ($d) => [$d->id => $outreach->deliveryPlan($d, manual: true)]);
        $assistedBlocks = $pending->mapWithKeys(fn ($d) => [$d->id => $outreach->assistedBlock($d)]);

        // The numbers that prospect: never the official one, even when it is the default.
        $channels = $this->empresa->whatsappChannels()->prospecting()->orderByDesc('is_default')->orderBy('id')->get();
        $scheduler = app(OutreachScheduler::class);
        $usedToday = $channels->mapWithKeys(fn ($channel) => [$channel->id => $scheduler->usedToday($channel)]);

        $nextSteps = $drafts->mapWithKeys(function ($draft) use ($plans) {
            $reason = $draft->status === 'failed'
                ? OutreachException::messageKeyFor((string) $draft->erro)
                : ($plans[$draft->id]['reason'] ?? null);

            return [$draft->id => $reason ? $this->nextSteps($reason) : []];
        });

        return view('livewire.leads.outreach-queue', [
            'nextSteps' => $nextSteps,
            'drafts'    => $drafts,
            'plans'     => $plans,
            'assistedBlocks' => $assistedBlocks,
            'channels'  => $channels,
            'usedToday' => $usedToday,
            // Lower than the configured limit while a new number warms up.
            'dailyCaps' => $channels->mapWithKeys(fn ($channel) => [$channel->id => $scheduler->dailyCap($channel)]),
            'timezone'  => $this->empresa->timezone ?: config('app.timezone'),
        ]);
    }
}
