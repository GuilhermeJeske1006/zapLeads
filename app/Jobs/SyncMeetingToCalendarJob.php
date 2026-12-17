<?php

namespace App\Jobs;

use App\Models\CalendarConnection;
use App\Models\Meeting;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\Google\CalendarException;
use App\Services\Agenda\Google\GoogleCalendarClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Outbox of the agenda: puts a booked meeting on the connected Google calendar (with a Meet link)
 * or takes a cancelled one off. The event id comes from the meeting's uuid, so a retry after a
 * timeout finds the event Google already created instead of making a second one.
 */
class SyncMeetingToCalendarJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;
    public int $timeout = 60;

    public function __construct(public readonly int $meetingId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    /** The calendar a meeting belongs on: its seller's, or the empresa's own when it has no seller. */
    public static function target(Meeting $meeting): ?CalendarConnection
    {
        return CalendarConnection::for((int) $meeting->empresa_id, $meeting->seller_id ? (int) $meeting->seller_id : null);
    }

    public function handle(GoogleCalendarClient $google, AvailabilityService $availability): void
    {
        $lock = Cache::lock("meeting-sync:{$this->meetingId}", 90);
        if (!$lock->get()) {
            $this->release(30);

            return;
        }

        try {
            $meeting = Meeting::with(['lead', 'empresa', 'seller'])->find($this->meetingId);
            if (!$meeting || !($connection = self::target($meeting))) {
                return;
            }
            $eventId = $meeting->externo_evento_id ?: GoogleCalendarClient::eventId((string) $meeting->uuid);

            if ($meeting->status !== Meeting::SCHEDULED) {
                if ($meeting->externo_evento_id !== null || $meeting->sync_status !== null) {
                    $google->delete($connection, $eventId);
                    $meeting->update(['sync_status' => Meeting::SYNC_DONE, 'sync_erro' => null]);
                }

                return;
            }

            $event = $google->find($connection, $eventId) ?? $google->insert($connection, $this->event($meeting, $eventId, $availability));
            $meeting->update([
                'externo_provedor'  => CalendarConnection::GOOGLE,
                'externo_evento_id' => mb_substr((string) ($event['id'] ?? $eventId), 0, 255),
                'conferencia_url'   => self::conferenceUrl($event),
                'sync_status'       => Meeting::SYNC_DONE,
                'sync_erro'         => null,
            ]);

            // Cancelled while we were creating it: take it off again.
            if (Meeting::whereKey($meeting->id)->value('status') !== Meeting::SCHEDULED) {
                self::dispatch($meeting->id)->delay(now()->addSeconds(5));
            }
        } catch (CalendarException $e) {
            Meeting::whereKey($this->meetingId)->update([
                'sync_status' => $e->ambiguous ? Meeting::SYNC_UNKNOWN : Meeting::SYNC_PENDING,
                'sync_erro'   => mb_substr($e->reason, 0, 60),
            ]);
            if ($e->reason === 'revoked' || $e->reason === 'scope') {
                // Retrying can't help: the user has to connect the calendar again.
                $this->fail($e);

                return;
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $e): void
    {
        Meeting::whereKey($this->meetingId)->update([
            'sync_status' => Meeting::SYNC_FAILED,
            'sync_erro'   => mb_substr($e instanceof CalendarException ? $e->reason : 'error', 0, 60),
        ]);
        Log::warning('Meeting could not be put on the calendar', ['meeting_id' => $this->meetingId, 'error' => $e?->getMessage()]);
    }

    private function event(Meeting $meeting, string $eventId, AvailabilityService $availability): array
    {
        $empresa = $meeting->empresa;
        $lead = $meeting->lead;
        $tz = $empresa?->timezone ?: config('app.timezone');
        $locale = $empresa?->locale ?: 'pt_BR';

        return [
            'id'          => $eventId,
            'summary'     => __('calendar.google_event_title', ['lead' => (string) ($lead?->nome ?? '—')], $locale),
            'description' => __('calendar.google_event_description', [
                'lead'     => (string) ($lead?->nome ?? '—'),
                'telefone' => (string) ($lead?->telefone_e164 ?? $lead?->telefone ?? '—'),
                'quando'   => $empresa ? $availability->label($empresa, $meeting->starts_at) : '',
            ], $locale),
            'start' => ['dateTime' => $meeting->starts_at->copy()->setTimezone($tz)->toIso8601String(), 'timeZone' => $tz],
            'end'   => ['dateTime' => $meeting->ends_at->copy()->setTimezone($tz)->toIso8601String(), 'timeZone' => $tz],
            'conferenceData' => [
                'createRequest' => ['requestId' => (string) $meeting->uuid, 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']],
            ],
            'extendedProperties' => ['private' => [GoogleCalendarClient::PROPERTY => (string) $meeting->uuid]],
            'reminders' => ['useDefault' => true],
        ];
    }

    private static function conferenceUrl(array $event): ?string
    {
        $url = $event['hangoutLink'] ?? collect($event['conferenceData']['entryPoints'] ?? [])
            ->firstWhere('entryPointType', 'video')['uri'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://') ? mb_substr($url, 0, 500) : null;
    }
}
