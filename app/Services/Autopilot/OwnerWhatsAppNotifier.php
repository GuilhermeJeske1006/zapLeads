<?php

namespace App\Services\Autopilot;

use App\Models\AutomationIncident;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\WhatsAppChannel;
use App\Services\Agenda\AvailabilityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends operational alerts, meeting updates and digests straight to the owner's WhatsApp so the
 * business can run hands-free without anyone logging into the dashboard daily.
 */
class OwnerWhatsAppNotifier
{
    public function __construct(private readonly WhatsAppService $whatsApp) {}

    public function recipientPhone(Empresa $empresa, ?WhatsAppChannel $channel = null): ?string
    {
        $channelPhone = $channel && (int) $channel->empresa_id === (int) $empresa->id
            ? trim((string) ($channel->handoff_whatsapp ?? ''))
            : '';
        $raw = $channelPhone !== '' ? $channelPhone : trim((string) ($empresa->notificar_dono_telefone ?: $empresa->whatsapp));
        if ($raw === '') {
            return null;
        }

        return Phone::canonical($raw, $empresa->country ?: 'BR');
    }

    public function send(
        Empresa $empresa,
        string $text,
        string $dedupeKey = '',
        int $cooldownMinutes = 0,
        ?WhatsAppChannel $channel = null,
    ): bool
    {
        $hasChannelRecipient = $channel
            && (int) $channel->empresa_id === (int) $empresa->id
            && trim((string) ($channel->handoff_whatsapp ?? '')) !== '';
        if ((!$empresa->notificar_dono_whatsapp && !$hasChannelRecipient) || trim($text) === '') {
            return false;
        }

        $phone = $this->recipientPhone($empresa, $channel);
        if ($phone === null) {
            return false;
        }

        $sender = $empresa->whatsappChannels()->sendable()->orderByDesc('is_default')->orderBy('id')->get()
            ->first(fn ($candidate) => !$candidate->isUnlinked());
        if (!$sender) {
            return false;
        }

        if ($dedupeKey !== '' && $cooldownMinutes > 0) {
            $cacheKey = "owner_wa_notify:{$empresa->id}:{$dedupeKey}";
            if (!Cache::add($cacheKey, true, now()->addMinutes($cooldownMinutes))) {
                return false;
            }
        }

        try {
            $result = $this->whatsApp->sendTextMessage($phone, $text, $empresa->id, $sender);

            return (bool) ($result['success'] ?? false);
        } catch (\Throwable $e) {
            Log::warning('Owner WhatsApp notification failed', [
                'empresa_id' => $empresa->id,
                'error_class' => $e::class,
            ]);

            return false;
        }
    }

    public function notifyIncident(Empresa $empresa, AutomationIncident $incident): bool
    {
        $locale = $empresa->locale ?: 'pt_BR';
        $kind = explode(':', $incident->key, 2)[0];
        $description = __("operations.incident_{$kind}", [], $locale);
        $text = __('operations.wa_alert_body', [
            'empresa' => $empresa->nome,
            'mensagem' => $description,
            'id' => $incident->id,
        ], $locale);

        return $this->send(
            $empresa,
            $text,
            dedupeKey: "incident:{$incident->key}",
            cooldownMinutes: max(1, (int) config('operations.owner_whatsapp_alert_cooldown_minutes', 60)),
        );
    }

    /** @param array<string, mixed> $metrics */
    public function notifyDigest(Empresa $empresa, array $metrics): bool
    {
        $locale = $empresa->locale ?: 'pt_BR';
        $lines = [__('operations.wa_digest_header', ['empresa' => $empresa->nome], $locale)];
        foreach (['sent', 'meetings', 'interested', 'humans', 'incidents', 'cost'] as $key) {
            if (array_key_exists($key, $metrics)) {
                $lines[] = '• ' . __('operations.metric_' . $key, [], $locale) . ': ' . $metrics[$key];
            }
        }

        return $this->send($empresa, implode("\n", $lines));
    }

    public function notifyMeeting(Empresa $empresa, Lead $lead, string $motivo, Meeting $meeting, ?string $antes = null): bool
    {
        $locale = $empresa->locale ?: 'pt_BR';
        $quando = app(AvailabilityService::class)->label($empresa, $meeting->starts_at);
        $phone = $lead->telefone_e164 ?: $lead->telefone;

        $lines = [
            __('operations.wa_meeting_' . $motivo, [
                'empresa' => $empresa->nome,
                'lead' => $lead->nome,
                'quando' => $quando,
            ], $locale),
        ];

        if ($phone) {
            $lines[] = __('messages.prospect_mail_phone', ['telefone' => $phone], $locale);
        }
        if ($meeting->seller) {
            $lines[] = __('sellers.owner_mail_line', ['vendedor' => $meeting->seller->nome], $locale);
        }
        if ($antes !== null) {
            $lines[] = __('messages.prospect_scheduled_mail_moved', ['quando' => $antes], $locale);
        }

        return $this->send(
            $empresa,
            implode("\n", $lines),
            dedupeKey: "meeting:{$meeting->id}:{$motivo}",
            cooldownMinutes: 5,
        );
    }
}
