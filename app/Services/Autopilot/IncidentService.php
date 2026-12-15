<?php

namespace App\Services\Autopilot;

use App\Models\AutomationIncident;
use App\Models\Empresa;
use App\Notifications\OperationAlert;
use Illuminate\Support\Facades\Log;

class IncidentService
{
    public function open(Empresa $empresa, string $key, array $details = [], string $severity = 'warning'): AutomationIncident
    {
        $incident = AutomationIncident::firstOrCreate(
            ['empresa_id' => $empresa->id, 'key' => $key],
            ['details' => $details, 'severity' => $severity],
        );
        if ($incident->resolved_at !== null) {
            $incident->fill(['attempts' => 0, 'next_retry_at' => null, 'last_alerted_at' => null]);
        }
        $incident->fill(['details' => $details, 'severity' => $severity, 'resolved_at' => null])->save();

        return $incident;
    }

    public function resolve(Empresa $empresa, string $key): void
    {
        AutomationIncident::where('empresa_id', $empresa->id)->where('key', $key)
            ->whereNull('resolved_at')->update(['resolved_at' => now()]);
    }

    public function alert(Empresa $empresa, AutomationIncident $incident): void
    {
        if (!$empresa->user || $incident->last_alerted_at?->gt(now()->subHours(config('operations.alert_repeat_hours')))) {
            return;
        }

        try {
            $empresa->user->notifyNow((new OperationAlert($incident))->locale($empresa->locale ?: 'pt_BR'));
            app(OwnerWhatsAppNotifier::class)->notifyIncident($empresa, $incident);
            $incident->update(['last_alerted_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('Operation alert failed', ['incident_id' => $incident->id, 'error_class' => $e::class]);
        }
    }
}
