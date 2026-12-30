<?php

namespace App\Jobs;

use App\Models\OutreachDraft;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Sends an approved draft at its scheduled slot, unless it was skipped in the meantime. */
class SendOutreachDraftJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** A responsible number that is down is tried again this often, for this long. */
    private const TRANSIENT_RETRY_MINUTES = 30;
    public const TRANSIENT_DAYS = 3;

    public function __construct(
        public readonly int $draftId,
    ) {}

    public function handle(OutreachService $outreach): void
    {
        $draft = OutreachDraft::find($this->draftId);

        if ($draft?->status !== 'approved') {
            return;
        }

        try {
            if ($outreach->deferMissedSlot($draft)) {
                return;
            }
            $outreach->send($draft);
        } catch (OutreachException $e) {
            // The lead's own number is down for now: wait for it instead of failing or switching numbers.
            if ($e->isTransient() && $draft->updated_at?->gt(now()->subDays(self::TRANSIENT_DAYS))) {
                // toBase(): updated_at is the approval, which this limit and "did they write since?" read.
                OutreachDraft::whereKey($draft->id)->where('status', 'approved')->toBase()->update(['erro' => $e->reason]);
                self::dispatch($draft->id)->delay(now()->addMinutes(self::TRANSIENT_RETRY_MINUTES));

                return;
            }
            OutreachDraft::whereKey($draft->id)->where('status', 'approved')
                ->update(['status' => 'failed', 'erro' => $e->reason]);
        }
    }
}
