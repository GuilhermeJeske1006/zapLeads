<?php

namespace App\Services\Agenda;

use App\Jobs\SyncMeetingToCalendarJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\Seller;
use App\Notifications\ProspectNeedsYou;
use App\Notifications\SellerMeetingInvite;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\LeadFunnel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Books, moves and cancels meetings. The only writer of the meetings table. */
class MeetingService
{
    /** Funnel stages a booking can come from: later ones and discarded leads are left alone. */
    public const BOOKABLE = ['novo', 'abordado', 'respondeu', 'reuniao'];

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly FollowUpCadence $cadence,
        private readonly LeadFunnel $funnel,
    ) {}

    /**
     * Books $slot ("AAAA-MM-DD HH:MM" in the empresa's timezone) for the lead, moving the meeting
     * they already have. With sellers, one who is free then takes it. Null when the time isn't free
     * or the lead can't be booked.
     */
    public function book(Lead $lead, string $slot, ?Conversation $conversation = null, string $origem = 'bot'): ?Meeting
    {
        $lead->refresh();
        $empresa = $lead->empresa;
        if (!$empresa || $lead->isOptedOut() || !in_array($lead->status ?? 'novo', self::BOOKABLE, true)
            || ($conversation && ((int) $conversation->empresa_id !== (int) $empresa->id
                || ($conversation->lead_id !== null && (int) $conversation->lead_id !== (int) $lead->id)))) {
            return null;
        }

        $current = $this->upcoming($lead);
        $tz = $empresa->timezone ?: config('app.timezone');
        $slot = trim($slot);
        if ($current && $current->starts_at->setTimezone($tz)->format('Y-m-d H:i') === $slot) {
            return $current;
        }

        $start = $this->availability->find($empresa, $slot)?->setTimezone(config('app.timezone'));
        if ($start === null) {
            return null;
        }

        // Read external calendars before taking database locks.
        $sellers = $empresa->sellers()->active()->exists()
            ? $this->inTurn($empresa, $start, $current)
            : ($this->availability->ownCalendarFree($empresa, $start) ? [null] : []);
        $availabilityFields = array_flip(['timezone', 'agenda_dias', 'agenda_inicio', 'agenda_fim',
            'agenda_duracao', 'agenda_antecedencia_horas', 'agenda_horizonte_dias']);

        [$meeting, $replaced, $created] = DB::transaction(function () use ($empresa, $lead, $conversation, $origem, $start, $sellers, $availabilityFields) {
            $tenant = Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $lockedLead = $tenant->leads()->whereKey($lead->id)->lockForUpdate()->first();
            if (!$lockedLead || $lockedLead->isOptedOut() || !in_array($lockedLead->status ?? 'novo', self::BOOKABLE, true)
                || array_intersect_key($tenant->getRawOriginal(), $availabilityFields) !== array_intersect_key($empresa->getRawOriginal(), $availabilityFields)
                || ($origem === 'bot' && ($tenant->operacao_pausada_at
                    || $lockedLead->meetings()->where('cancelled_by_owner', true)->where('starts_at', $start)->exists()))) {
                return [null, null, false];
            }
            $current = $this->upcoming($lockedLead);
            if ($current && $current->starts_at->eq($start)) {
                return [$current, null, false];
            }

            // A stale availability check cannot reserve a new, overlapping interval.
            $end = $start->addMinutes(max(10, (int) $tenant->agenda_duracao));
            foreach ($sellers as $candidate) {
                $active = $tenant->sellers()->active();
                if ($candidate) {
                    $seller = $active->find($candidate->id);
                    if (!$seller || $seller->calendar_url !== $candidate->calendar_url) {
                        continue;
                    }
                } elseif ($active->exists()) {
                    continue;
                }
                $conflict = Meeting::scheduled()->where('empresa_id', $tenant->id)
                    ->when($current, fn ($query) => $query->whereKeyNot($current->id))
                    ->when($candidate, fn ($query) => $query->where(fn ($sameResource) => $sameResource
                        ->where('seller_id', $candidate->id)->orWhereNull('seller_id')))
                    ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
                if ($conflict) {
                    continue;
                }

                $current?->update(['status' => Meeting::CANCELLED, 'slot_key' => null]);
                $meeting = Meeting::create([
                    'empresa_id' => $tenant->id,
                    'lead_id' => $lockedLead->id,
                    'conversation_id' => $conversation?->id,
                    'seller_id' => $candidate?->id,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'slot_key' => $start->format('Y-m-d H:i') . ($candidate ? "#{$candidate->id}" : ''),
                    'origem' => $origem,
                ]);
                $lockedLead->update([
                    'reuniao_quando' => $this->availability->label($tenant, $meeting->starts_at),
                    'reuniao_combinada_em' => now(),
                ]);
                $this->funnel->move($lockedLead, 'reuniao');

                return [$meeting, $current, true];
            }

            return [null, null, false];
        });

        if ($created) {
            $lead->refresh();
            $this->sync($meeting);
            if ($replaced) {
                $this->sync($replaced);
                $this->tellSeller($replaced);
            }
            $this->tellSeller($meeting);
            $antes = $replaced ? $this->availability->label($empresa, $replaced->starts_at) : null;
            $this->tellOwner($lead, ProspectNeedsYou::SCHEDULED, $meeting, $antes);
        }

        return $meeting;
    }

    /** The lead's next scheduled meeting. */
    public function upcoming(Lead $lead): ?Meeting
    {
        return $lead->meetings()->scheduled()->where('ends_at', '>', now())->orderBy('starts_at')->first();
    }

    /**
     * Frees the time. $notify: the contact or an opt-out cancelled it, so the owner is told; when
     * the owner cancels there is nobody to tell. The lead goes back to "respondeu".
     */
    public function cancel(Meeting $meeting, bool $notify = true): void
    {
        if ($meeting->status !== Meeting::SCHEDULED) {
            return;
        }

        $meeting->update(['status' => Meeting::CANCELLED, 'slot_key' => null, 'cancelled_by_owner' => !$notify]);

        $this->sync($meeting);
        $this->tellSeller($meeting);

        $lead = $meeting->lead;
        if ($lead && !$this->upcoming($lead)) {
            $lead->update(['reuniao_quando' => null, 'reuniao_combinada_em' => null]);
            if ($lead->status === 'reuniao') {
                $lead->update(['status' => 'respondeu']);
            }
        }

        if ($notify && $lead) {
            $this->tellOwner($lead, ProspectNeedsYou::CANCELLED, $meeting);
        }
    }

    /** Opt-out or discarded lead: nothing of theirs stays on the calendar. */
    public function cancelAll(Lead $lead, bool $notify = true): void
    {
        $lead->meetings()->scheduled()->where('ends_at', '>', now())->get()
            ->each(fn (Meeting $meeting) => $this->cancel($meeting, $notify));
    }

    /** The owner says how it went: a no-show is only ever recorded by a person. */
    public function close(Meeting $meeting, string $status): void
    {
        if ($meeting->status === Meeting::SCHEDULED && in_array($status, [Meeting::DONE, Meeting::NO_SHOW], true)) {
            $meeting->update([
                'status' => $status,
                'slot_key' => null,
                'resultado' => $status === Meeting::DONE ? Meeting::RESULT_HELD : Meeting::RESULT_NO_SHOW,
            ]);
        }
    }

    /** The meeting goes to (or leaves) the connected Google calendar, through the queue. */
    private function sync(Meeting $meeting): void
    {
        if (SyncMeetingToCalendarJob::target($meeting) === null) {
            return;
        }
        if ($meeting->status === Meeting::SCHEDULED) {
            $meeting->update(['sync_status' => Meeting::SYNC_PENDING]);
        } elseif ($meeting->externo_evento_id === null && $meeting->sync_status === null) {
            return;
        }
        SyncMeetingToCalendarJob::dispatch($meeting->id)->afterCommit();
    }

    /**
     * Free sellers, whoever should take it first: the one who already has this lead's meeting,
     * then the one with the fewest ahead.
     *
     * @return list<Seller>
     */
    private function inTurn(Empresa $empresa, CarbonImmutable $start, ?Meeting $current): array
    {
        $load = Meeting::scheduled()->where('empresa_id', $empresa->id)->where('ends_at', '>', now())
            ->whereNotNull('seller_id')->selectRaw('seller_id, count(*) as total')->groupBy('seller_id')->pluck('total', 'seller_id');
        $free = $this->availability->freeSellers($empresa, $start);

        usort($free, fn (Seller $a, Seller $b) => [$a->id !== $current?->seller_id, (int) ($load[$a->id] ?? 0), $a->id]
            <=> [$b->id !== $current?->seller_id, (int) ($load[$b->id] ?? 0), $b->id]);

        return $free;
    }

    /** The seller gets the invite, or its cancellation, so their own calendar follows. */
    private function tellSeller(Meeting $meeting): void
    {
        $seller = $meeting->seller;
        if ($seller?->email) {
            $locale = $meeting->empresa?->locale ?: 'pt_BR';
            Notification::route('mail', $seller->email)->notify((new SellerMeetingInvite($meeting->id))->locale($locale));
        }
    }

    private function tellOwner(Lead $lead, string $motivo, Meeting $meeting, ?string $antes = null): void
    {
        $this->cadence->stop($lead, 'stopped');
        $empresa = $lead->empresa;
        $empresa?->user?->notify((new ProspectNeedsYou($lead, $motivo, $meeting->id, $antes))->locale($empresa->locale ?: 'pt_BR'));
        if ($empresa) {
            app(\App\Services\Autopilot\OwnerWhatsAppNotifier::class)->notifyMeeting($empresa, $lead, $motivo, $meeting, $antes);
        }
    }
}
