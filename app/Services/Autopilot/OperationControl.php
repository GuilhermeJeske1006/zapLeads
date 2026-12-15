<?php

namespace App\Services\Autopilot;

use App\Jobs\RunAutopilotJob;
use App\Models\Empresa;
use App\Models\Seller;
use App\Services\Agenda\AvailabilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationControl
{
    public function activate(Empresa $empresa, bool $fullAuto = false, ?string $ownerCalendarUrl = null): void
    {
        $empresa->refresh();
        $blockers = app(AutopilotService::class)->blockers($empresa);
        if (app(AvailabilityService::class)->freeSlots($empresa) === []) {
            $blockers[] = 'agenda';
        }
        if ($blockers) {
            throw ValidationException::withMessages(['operation' => __('operations.activation_blocked', ['reasons' => implode(', ', $blockers)])]);
        }

        $updates = [
            'piloto_ativo' => true,
            'bot_ativo' => true,
            'agenda_ativa' => true,
            'operacao_pausada_at' => null,
            'piloto_ativado_at' => now(),
        ];

        if ($fullAuto) {
            $updates['prospeccao_envio_automatico'] = true;
            $updates['indicacao_envio_automatico'] = true;
            if ((int) $empresa->piloto_retorno_bot_horas <= 0) {
                $updates['piloto_retorno_bot_horas'] = max(1, (int) config('operations.default_bot_return_hours', 24));
            }
            if ((int) $empresa->reuniao_auto_encerrar_horas <= 0) {
                $updates['reuniao_auto_encerrar_horas'] = max(1, (int) config('operations.default_meeting_auto_close_hours', 4));
            }
            if (app(OwnerWhatsAppNotifier::class)->recipientPhone($empresa) !== null) {
                $updates['notificar_dono_whatsapp'] = true;
            }
        }

        $empresa->update($updates);

        $calendarUrl = trim((string) $ownerCalendarUrl);
        if ($fullAuto && $calendarUrl !== '' && !$empresa->sellers()->active()->exists()) {
            Seller::create([
                'empresa_id' => $empresa->id,
                'nome' => $empresa->nome_vendedor ?: ($empresa->user?->name ?: $empresa->nome),
                'email' => $empresa->user?->email,
                'calendar_url' => $calendarUrl,
                'ativo' => true,
            ]);
        }

        RunAutopilotJob::dispatch($empresa->id);
    }

    public function pause(Empresa $empresa): void
    {
        DB::transaction(function () use ($empresa) {
            $empresa->update(['operacao_pausada_at' => now()]);
            $empresa->outreachDrafts()->whereIn('status', ['generating', 'draft', 'approved'])
                ->update(['status' => 'skipped', 'erro' => 'operation_paused']);
            DB::table('sequence_enrollments')->whereIn('lead_id', $empresa->leads()->select('id'))
                ->where('status', 'active')->update(['status' => 'stopped']);
        });
    }
}
