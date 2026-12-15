<?php

namespace App\Services\Agenda;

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
use Illuminate\Database\UniqueConstraintViolationException;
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
        $empresa = $lead->empresa;
        if (!$empresa || $lead->isOptedOut() || !in_array($lead->status ?? 'novo', self::BOOKABLE, true)) {
            return null;
        }

        $current = $this->upcoming($lead);
        $tz = $empresa->timezone ?: config('app.timezone');
        // The model repeats the agreed time in later turns: that is the same meeting.
        if ($current && $current->starts_at->setTimezone($tz)->format('Y-m-d H:i') === trim($slot)) {
            return $current;
        }

        $start = $this->availability->find($empresa, $slot);
        if ($start === null) {
            return null;
        }
        $start = $start->setTimezone(config('app.timezone'));

        // The chat still shows the old confirmation, and the model may repeat it.
        if ($origem === 'bot' && $lead->meetings()->where('cancelled_by_owner', true)->where('starts_at', $start)->exists()) {
            return null;
        }

        // null: the empresa has no sellers and the agenda is a single one.
        $sellers = $empresa->sellers()->active()->exists() ? $this->inTurn($empresa, $start, $current) : [null];

        $meeting = null;
        foreach ($sellers as $seller) {
            try {
                $meeting = DB::transaction(function () use ($empresa, $lead, $conversation, $origem, $start, $current, $seller) {
                    $current?->update(['status' => Meeting::CANCELLED, 'slot_key' => null]);

                    return Meeting::create([
                        'empresa_id'      => $empresa->id,
                        'lead_id'         => $lead->id,
                        'conversation_id' => $conversation?->id,
                        'seller_id'       => $seller?->id,
                        'starts_at'       => $start,
                        'ends_at'         => $start->addMinutes(max(10, (int) $empresa->agenda_duracao)),
                        'slot_key'        => $start->format('Y-m-d H:i') . ($seller ? "#{$seller->id}" : ''),
                        'origem'          => $origem,
                    ]);
                });
                break;
            } catch (UniqueConstraintViolationException) {
                // Another conversation took this seller's time a moment ago.
                $current?->refresh();
            }
        }
        if ($meeting === null) {
            return null;
        }

        if ($current) {
            $this->tellSeller($current);
        }
        $this->tellSeller($meeting);

        $lead->update([
            'reuniao_quando'       => $this->availability->label($empresa, $meeting->starts_at),
            'reuniao_combinada_em' => now(),
        ]);
        $this->funnel->move($lead, 'reuniao');
        $antes = $current ? $this->availability->label($empresa, $current->starts_at) : null;
        $this->tellOwner($lead, ProspectNeedsYou::SCHEDULED, $meeting, $antes);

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

    /** The owner says how it went. */
    public function close(Meeting $meeting, string $status): void
    {
        if ($meeting->status === Meeting::SCHEDULED && in_array($status, [Meeting::DONE, Meeting::NO_SHOW], true)) {
            $meeting->update(['status' => $status, 'slot_key' => null]);
        }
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
