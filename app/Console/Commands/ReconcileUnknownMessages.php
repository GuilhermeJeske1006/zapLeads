<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Models\OutreachDraft;
use App\Services\Autopilot\IncidentService;
use Illuminate\Console\Command;

/**
 * Sends whose outcome is unknown (status "unknown": a timeout after the request left). A status
 * webhook settles most of them on its own. Neither WuzAPI nor the Cloud API can be asked about a
 * message by id, so after a while without one a person decides: the draft is flagged and an
 * incident opened. Nothing is sent again from here.
 */
class ReconcileUnknownMessages extends Command
{
    public const REVIEW = 'delivery_unknown';

    protected $signature = 'messages:reconcile-unknown {--minutes=30 : how long a webhook may take}';

    protected $description = 'Hands sends with an unknown outcome to a person after a while without a status';

    public function handle(IncidentService $incidents): int
    {
        $handed = 0;

        Message::where('status', 'unknown')
            ->where('updated_at', '<=', now()->subMinutes((int) $this->option('minutes')))
            ->where(fn ($q) => $q->whereNull('error_code')->orWhere('error_code', '!=', self::REVIEW))
            ->with('conversation.empresa')
            ->chunkById(100, function ($messages) use ($incidents, &$handed) {
                foreach ($messages as $message) {
                    $empresa = $message->conversation?->empresa;
                    // Claimed first, so overlapping runs hand it over once.
                    if (!$empresa || Message::whereKey($message->id)->where('status', 'unknown')
                        ->update(['error_code' => self::REVIEW]) === 0) {
                        continue;
                    }

                    if ($message->outreach_draft_id) {
                        OutreachDraft::where('empresa_id', $empresa->id)->whereKey($message->outreach_draft_id)
                            ->update(['erro' => self::REVIEW]);
                    }

                    $incidents->open($empresa, "delivery:{$message->id}", [
                        'message_id' => $message->id,
                        'conversation_id' => $message->conversation_id,
                        'outreach_draft_id' => $message->outreach_draft_id,
                    ]);
                    $handed++;
                }
            });

        $this->info("Handed to review: {$handed}");

        return self::SUCCESS;
    }
}
