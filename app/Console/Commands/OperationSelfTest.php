<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\Autopilot\OperationControl;
use App\Services\Autopilot\OperationHealth;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\Simulator\SimulatorSandbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Deterministic production smoke test: fresh isolated data, no AI or outbound network calls. */
class OperationSelfTest extends Command
{
    protected $signature = 'operations:self-test';

    protected $description = 'Exercise send, agenda, human handoff and pause in an isolated simulator';

    public function handle(SimulatorSandbox $sandbox, OperationHealth $health): int
    {
        $previous = config('simulator.path');
        $previousHttp = clone Http::getFacadeRoot();
        $directory = storage_path('app/operations-self-test/'.Str::uuid());
        config(['simulator.path' => $directory]);
        $checks = [];
        try {
            $sandbox->create(1);
            $sandbox->run(1, function () use (&$checks) {
                // Any unexpected Laravel HTTP request fails instead of touching a provider.
                Http::preventStrayRequests();
                $id = DB::table('users')->insertGetId(['name' => 'Self test', 'email' => 'probe@sandbox.invalid', 'password' => Str::random(40)]);
                $empresa = Empresa::create(['user_id' => $id, 'nome' => 'Sandbox', 'agenda_ativa' => true, 'bot_ativo' => true])->fresh();
                $channel = WhatsAppChannel::create([
                    'empresa_id' => $empresa->id, 'nome' => 'Sandbox', 'numero' => '+5547900000000',
                    'provider' => 'wuzapi', 'provider_account_id' => 'sandbox', 'provider_token' => 'sandbox',
                    'status' => 'connected', 'ativo' => true, 'is_default' => true,
                ]);
                $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Teste', 'telefone' => '+5547900000001', 'source' => 'manual', 'status' => 'novo']);
                app(\App\Services\Prospecting\ContactPermissionService::class)->grant($empresa, $lead->telefone_e164, 'written_request', 'Autorização fictícia exclusiva do autoteste isolado.');
                $draft = OutreachDraft::create([
                    'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'whatsapp_channel_id' => $channel->id,
                    'status' => 'approved', 'texto_final' => 'Oi! Vocês trabalham com horário marcado?',
                ]);
                $message = app(OutreachService::class)->send($draft);
                $checks['delivery'] = $message->fresh()->status === 'delivered';
                try {
                    app(OutreachService::class)->send($draft->fresh());
                    $checks['duplicate_blocked'] = false;
                } catch (OutreachException) {
                    $checks['duplicate_blocked'] = $draft->fresh()->status === 'sent' && $message->conversation->messages()->count() === 1;
                }
                $conversation = Conversation::query()->firstOrFail();
                $conversation->requestHuman();
                $checks['human_handoff'] = ! $conversation->botMayReply();
                $conversation->returnToBot();
                $checks['human_resume'] = $conversation->botMayReply();
                $slot = app(AvailabilityService::class)->freeSlots($empresa)[0] ?? null;
                $meeting = $slot ? app(MeetingService::class)->book($lead->fresh(), $slot->format('Y-m-d H:i'), $conversation) : null;
                $checks['meeting'] = $meeting !== null;
                app(OperationControl::class)->pause($empresa);
                $checks['pause'] = ! $conversation->fresh()->botMayReply();
            });
        } catch (\Throwable $e) {
            $checks['execution'] = false;
            Log::warning('Operation self test failed', ['error_class' => $e::class]);
        } finally {
            $sandbox->delete(1);
            File::deleteDirectory($directory);
            config(['simulator.path' => $previous]);
            Http::swap($previousHttp);
        }
        $passed = count($checks) === 6 && ! in_array(false, $checks, true);
        $health->beat('self-test', ['passed' => $passed, 'checks' => $checks]);
        $this->line(json_encode(['passed' => $passed, 'checks' => $checks], JSON_THROW_ON_ERROR));

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
