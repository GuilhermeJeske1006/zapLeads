<?php

namespace App\Services\Autopilot;

use App\Jobs\RunAutopilotJob;
use App\Models\Empresa;
use App\Services\Agenda\AvailabilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationControl
{
    public function activate(Empresa $empresa): void
    {
        $empresa->refresh();
        $blockers = app(AutopilotService::class)->blockers($empresa);
        if (app(AvailabilityService::class)->freeSlots($empresa) === []) {
            $blockers[] = 'agenda';
        }
        if ($blockers) {
            throw ValidationException::withMessages(['operation' => __('operations.activation_blocked', ['reasons' => implode(', ', $blockers)])]);
        }

        $empresa->update([
            'piloto_ativo' => true, 'bot_ativo' => true, 'agenda_ativa' => true,
            'prospeccao_envio_automatico' => true, 'operacao_pausada_at' => null,
            'piloto_ativado_at' => now(),
        ]);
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
