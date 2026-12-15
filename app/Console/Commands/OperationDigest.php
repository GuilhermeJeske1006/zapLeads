<?php

namespace App\Console\Commands;

use App\Models\ApiUsage;
use App\Models\AutomationIncident;
use App\Models\Empresa;
use App\Models\Message;
use App\Notifications\OperationDigest as DigestNotification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class OperationDigest extends Command
{
    protected $signature = 'operations:digest';

    protected $description = 'Send due daily or weekly autonomous operation reports';

    public function handle(): int
    {
        $failed = false;
        Empresa::where('piloto_ativo', true)->eachById(function (Empresa $empresa) use (&$failed) {
            try {
                Cache::lock("operations:digest:{$empresa->id}", 300)->get(function () use ($empresa) {
                    $local = CarbonImmutable::now($empresa->timezone ?: config('app.timezone'));
                    $period = $empresa->piloto_resumo_frequencia === 'weekly' ? $local->startOfWeek() : $local->startOfDay();
                    if ($local->hour < 8 || ($empresa->piloto_ultimo_resumo_at && $empresa->piloto_ultimo_resumo_at->gte($period))) {
                        return;
                    }
                    if (! $empresa->user) {
                        return;
                    }
                    $since = $empresa->piloto_ultimo_resumo_at ?? $period->subDays($empresa->piloto_resumo_frequencia === 'weekly' ? 7 : 1);
                    $metrics = [
                        'sent' => Message::whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresa->id))
                            ->where('sender', 'user')->whereIn('status', ['sent', 'delivered', 'read'])->where('created_at', '>=', $since)->count(),
                        'meetings' => $empresa->meetings()->where('created_at', '>=', $since)->count(),
                        'humans' => $empresa->conversations()->where('automation_mode', 'awaiting_human')->count(),
                        'incidents' => AutomationIncident::where('empresa_id', $empresa->id)->whereNull('resolved_at')->count(),
                        'cost' => 'US$ '.number_format((float) ApiUsage::where('empresa_id', $empresa->id)->where('created_at', '>=', $since)->sum('custo_usd'), 4),
                    ];
                    $metrics += app(\App\Services\Metrics\FunnelReport::class)->outcomes($empresa->id, $since);
                    $empresa->user->notifyNow((new DigestNotification($metrics))->locale($empresa->locale ?: 'pt_BR'));
                    app(\App\Services\Autopilot\OwnerWhatsAppNotifier::class)->notifyDigest($empresa, $metrics);
                    $empresa->update(['piloto_ultimo_resumo_at' => now()]);
                });
            } catch (\Throwable $e) {
                $failed = true;
                Log::warning('Operation digest failed', ['empresa_id' => $empresa->id, 'error_class' => $e::class]);
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
