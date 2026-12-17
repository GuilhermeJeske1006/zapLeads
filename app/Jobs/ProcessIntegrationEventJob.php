<?php

namespace App\Jobs;

use App\Models\IntegrationEvent;
use App\Services\PostSale\VeddiEventProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/** Processes one inbox event; a processed or ignored one is never processed again. */
class ProcessIntegrationEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $eventId) {}

    public function handle(VeddiEventProcessor $processor): void
    {
        $event = IntegrationEvent::find($this->eventId);
        if (!$event) {
            return;
        }

        // One customer's events in sequence: two milestones written at once could both miss each other.
        $key = 'integration:' . $event->empresa_id . ':' . ($event->external_company_id ?? 'none');
        Cache::lock($key, 60)->block(20, function () use ($event, $processor) {
            $event->refresh();
            if (in_array($event->status, [IntegrationEvent::PROCESSED, IntegrationEvent::IGNORED], true)) {
                return;
            }
            $processor->process($event);
        });
    }

    public function failed(\Throwable $e): void
    {
        IntegrationEvent::whereKey($this->eventId)->whereNotIn('status', [IntegrationEvent::PROCESSED, IntegrationEvent::IGNORED])
            ->update(['status' => IntegrationEvent::FAILED, 'erro' => mb_substr(class_basename($e), 0, 120)]);
    }
}
