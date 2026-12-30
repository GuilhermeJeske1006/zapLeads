<?php

namespace App\Services\Autopilot;

use App\Jobs\RunAutopilotJob;
use App\Models\Empresa;
use App\Models\OutreachDraft;
use App\Services\Operations\KillSwitchService;
use App\Services\Prospecting\OutreachService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationControl
{
    public function activate(Empresa $empresa, bool $fullAuto = false): void
    {
        $empresa->refresh();
        $this->ensureMayActivate($empresa);
        $blockers = app(AutopilotService::class)->blockers($empresa);
        if ($blockers) {
            throw ValidationException::withMessages(['operation' => __('operations.activation_blocked', ['reasons' => implode(', ', $blockers)])]);
        }

        $updates = [
            'piloto_ativo' => true,
            'bot_ativo' => true,
            'operacao_pausada_at' => null,
            'piloto_ativado_at' => now(),
        ];

        if ($fullAuto) {
            $updates['prospeccao_envio_automatico'] = true;
            $updates['indicacao_envio_automatico'] = true;
            if ((int) $empresa->piloto_retorno_bot_horas <= 0) {
                $updates['piloto_retorno_bot_horas'] = max(1, (int) config('operations.default_bot_return_hours', 24));
            }
            if (app(OwnerWhatsAppNotifier::class)->recipientPhone($empresa) !== null) {
                $updates['notificar_dono_whatsapp'] = true;
            }
        }

        DB::transaction(function () use ($empresa, $updates) {
            $empresa = Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $this->ensureMayActivate($empresa);

            $empresa->update($updates);
        });
        $empresa->refresh();
        $this->restorePausedDrafts($empresa);

        RunAutopilotJob::dispatch($empresa->id);
    }

    /** What the pause took out of the queue goes back to review. Older than a week, the moment passed. */
    private function restorePausedDrafts(Empresa $empresa): void
    {
        $outreach = app(OutreachService::class);

        $empresa->outreachDrafts()->where('status', 'skipped')->where('erro', 'operation_paused')
            ->where('updated_at', '>=', now()->subDays(7))->orderByDesc('id')->get()
            ->each(fn (OutreachDraft $draft) => $outreach->restore($draft));
    }

    private function ensureMayActivate(Empresa $empresa): void
    {
        if (!app(KillSwitchService::class)->permitsAutomation($empresa, KillSwitchService::SCOPE_PROSPECTING, activating: true)) {
            throw ValidationException::withMessages(['operation' => __('operations.project_activation_blocked', [], $empresa->locale ?: 'pt_BR')]);
        }
    }

    public function pause(Empresa $empresa): void
    {
        DB::transaction(function () use ($empresa) {
            $empresa->update(['operacao_pausada_at' => now()]);
            $empresa->outreachDrafts()->whereIn('status', ['generating', 'draft', 'approved'])
                ->update(['status' => 'skipped', 'erro' => 'operation_paused']);
        });
    }
}
