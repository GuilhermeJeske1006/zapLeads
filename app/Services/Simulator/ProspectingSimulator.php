<?php

namespace App\Services\Simulator;

use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\Seller;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Services\InboundMessageService;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One prospect, from the first message to the meeting, through the same services production uses:
 * review queue, send, inbound webhook path, bot, referrals, opt-out and cold cadence. The user
 * plays the prospect. Everything happens inside SimulatorSandbox.
 */
class ProspectingSimulator
{
    /** The fictitious lead's number and ours: not assigned to anyone. */
    public const LEAD_PHONE = '+5547900000001';

    private const CHANNEL_PHONE = '+5547900000000';

    /** Empresa fields the screen may override: what changes how the agent sells and talks. */
    public const PROFILE_FIELDS = ['oferta_principal', 'problema_que_resolve', 'diferencial', 'oferta_de_entrada', 'ai_persona'];

    public function __construct(
        private readonly SimulatorSandbox $sandbox,
    ) {}

    /**
     * Starts over: copies the empresa's sales profile, creates the lead and writes the first message.
     *
     * @param array<string, string> $profile  PROFILE_FIELDS
     * @param array{nome: string, cidade?: string, segmento?: string, resumo?: string, decisor?: string, gancho?: string, dor?: string, estrategia: string} $lead
     */
    public function start(Empresa $empresa, array $profile, array $lead, bool $agenda): void
    {
        $attributes = $empresa->getAttributes();
        unset($attributes['id'], $attributes['user_id'], $attributes['slug'], $attributes['agenda_token']);
        $attributes = array_merge($attributes, array_intersect_key($profile, array_flip(self::PROFILE_FIELDS)), [
            'bot_ativo'                   => true,
            'bot_horario_inicio'          => null,
            'bot_horario_fim'             => null,
            'piloto_ativo'                => false,
            'prospeccao_envio_automatico' => false,
            'notificar_dono_whatsapp'     => false,
            // Pausing the real operation must not block a simulation: nothing here is ever sent.
            'operacao_pausada_at'         => null,
            'agenda_ativa'                => $agenda,
            // The sandbox has no brands table rows: a copied brand_id breaks the foreign key.
            'brand_id'                    => null,
        ]);

        // The real sellers and their calendars (read only): the free times are the real ones. No
        // e-mail address, so nothing could reach them from here.
        $sellers = $empresa->sellers()->active()->get()
            ->map(fn (Seller $s) => [...$s->getAttributes(), 'email' => null])->all();

        // The real images (rows only; the files are read from where they are).
        $materials = $empresa->salesMaterials()->where('ativo', true)->get()
            ->map(fn ($m) => $m->getAttributes())->all();

        $this->sandbox->create($empresa->id);
        $this->sandbox->run($empresa->id, function () use ($attributes, $lead, $sellers, $materials) {
            $userId = DB::table('users')->insertGetId([
                'name' => 'Simulador', 'email' => 'simulador@sandbox.invalid', 'password' => Str::random(40),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('empresas')->insert([...$attributes, 'user_id' => $userId]);
            $empresaId = DB::table('empresas')->value('id');
            foreach ($sellers as $seller) {
                unset($seller['id']);
                DB::table('sellers')->insert([...$seller, 'empresa_id' => $empresaId]);
            }
            foreach ($materials as $material) {
                DB::table('sales_materials')->insert([...$material, 'empresa_id' => $empresaId]);
            }

            $empresa = Empresa::query()->firstOrFail();
            WhatsAppChannel::create([
                'empresa_id' => $empresa->id, 'nome' => 'Simulador', 'numero' => self::CHANNEL_PHONE,
                'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => 'simulador',
                'provider_token' => 'simulador', 'webhook_hmac_key' => 'simulador', 'status' => 'connected',
                'is_default' => true, 'ativo' => true, 'limite_diario_prospeccao' => 1000,
            ]);

            // Asking for a referral only makes sense from a public company number: a number given
            // in the conversation then outranks it, as in production. A typed number would not be.
            $public = $lead['estrategia'] === 'pedir_indicacao';

            $record = Lead::create([
                'empresa_id'   => $empresa->id,
                'nome'         => $lead['nome'],
                'telefone'     => self::LEAD_PHONE,
                'cidade'       => ($lead['cidade'] ?? '') ?: null,
                'source'       => $public ? 'internet' : 'manual',
                'external_source' => $public ? 'overture' : null,
                'status'       => 'novo',
                'estrategia'   => $lead['estrategia'],
                'decisor_nome' => ($lead['decisor'] ?? '') ?: null,
                'ai_insights'  => array_filter(['match_score' => 85, 'gancho' => $lead['gancho'] ?? null, 'dor_provavel' => $lead['dor'] ?? null]),
                'dossie'       => array_filter(['segmento' => $lead['segmento'] ?? null, 'resumo' => $lead['resumo'] ?? null]),
            ]);

            app(\App\Services\Prospecting\ContactPermissionService::class)->grant($empresa, $record->telefone_e164, 'written_request', 'Autorização fictícia exclusiva do banco isolado do simulador.');
            app(OutreachService::class)->request($record);
        });
    }

    /** @throws OutreachException */
    public function approve(int $empresaId, int $draftId, string $texto, ?string $angulo): void
    {
        $this->sandbox->run($empresaId, function () use ($draftId, $texto, $angulo) {
            $draft = OutreachDraft::findOrFail($draftId);
            if ($angulo !== null) {
                $draft->variante_escolhida = $angulo;
                $draft->save();
            }
            // Inline queue: approving sends at once, ignoring the business-hours slot.
            $outreach = app(OutreachService::class);
            $outreach->approve($draft, $texto);
            // Scheduled jobs may defer to a future slot or an outer transaction's commit.
            // The sandbox must finish this fictitious send before restoring real providers.
            if ($draft->refresh()->status === 'approved') {
                $outreach->send($draft);
            }
        });
    }

    public function skip(int $empresaId, int $draftId): void
    {
        $this->sandbox->run($empresaId, fn () => app(OutreachService::class)->skip(OutreachDraft::findOrFail($draftId)));
    }

    public function retry(int $empresaId, int $draftId): void
    {
        $this->sandbox->run($empresaId, fn () => app(OutreachService::class)->retry(OutreachDraft::findOrFail($draftId)));
    }

    /** The prospect writes from $phone, as the webhook would deliver it. */
    public function reply(int $empresaId, string $phone, string $text, ?string $profileName, bool $autoReply = true): void
    {
        $this->sandbox->run($empresaId, function () use ($phone, $text, $profileName, $autoReply) {
            app(InboundMessageService::class)->store(
                WhatsAppChannel::query()->firstOrFail(),
                $phone,
                $text,
                'sim-' . Str::uuid(),
                $profileName ?: null,
                dispatchAutoReply: $autoReply,
            );
        });
    }

    /** Runs the pending bot reply for the latest unanswered lead burst on $phone. */
    public function triggerPendingReply(int $empresaId, string $phone): bool
    {
        return $this->sandbox->run($empresaId, function () use ($phone) {
            $conversation = $this->findConversation($phone);
            if (!$conversation || !$conversation->empresa?->bot_ativo || !$conversation->botMayReply()) {
                return false;
            }

            $latest = $this->pendingLeadMessage($conversation);
            if (!$latest) {
                return false;
            }

            AutoRespondJob::dispatchSync($conversation, (string) $latest->message, $latest->id);

            return true;
        });
    }

    /** Returns an awaiting_human/human conversation to the bot and optionally answers a pending lead message. */
    public function returnToBot(int $empresaId, string $phone, bool $replyPending = true): bool
    {
        return $this->sandbox->run($empresaId, function () use ($phone, $replyPending) {
            $conversation = $this->findConversation($phone);
            if (!$conversation || $conversation->status === 'blocked') {
                return false;
            }

            $conversation->returnToBot();

            if ($replyPending && $conversation->empresa?->bot_ativo && $conversation->botMayReply()) {
                if ($latest = $this->pendingLeadMessage($conversation)) {
                    AutoRespondJob::dispatchSync($conversation, (string) $latest->message, $latest->id);
                }
            }

            return true;
        });
    }

    /** Nobody answered: jumps to the next cold follow-up. False when the cadence is over. */
    public function advanceFollowUp(int $empresaId): bool
    {
        return $this->sandbox->run($empresaId, function () {
            $enrollment = SequenceEnrollment::where('status', 'active')->latest('id')->first();
            if (!$enrollment) {
                return false;
            }
            $enrollment->update(['next_send_at' => now()->subSecond()]);

            return app(FollowUpCadence::class)->due($enrollment, $enrollment->current_step) !== null;
        });
    }

    /** Everything the screen shows, as plain arrays; null when there is no simulation. */
    public function snapshot(int $empresaId): ?array
    {
        if (!$this->sandbox->exists($empresaId)) {
            return null;
        }

        return $this->sandbox->run($empresaId, function () {
            $lead = Lead::with('contacts', 'meetings')->first();
            if (!$lead) {
                return null;
            }
            $empresa = Empresa::query()->firstOrFail();
            $timezone = $empresa->timezone ?: config('app.timezone');
            $region = $empresa->country ?? 'BR';
            $enrollment = SequenceEnrollment::latest('id')->first();

            return [
                'lead' => [
                    'nome'            => $lead->nome,
                    'telefone'        => $lead->telefone_e164,
                    'status'          => $lead->status ?? 'novo',
                    'estrategia'      => $lead->estrategia,
                    'dono_confirmado' => $lead->dono_confirmado_em !== null,
                    'opted_out'       => $lead->isOptedOut(),
                    'reuniao_quando'  => $lead->reuniao_quando,
                ],
                'contacts' => $lead->contacts->map(fn ($c) => [
                    'numero'    => Phone::display($c->valor_e164, $region),
                    'primary'   => (bool) $c->is_primary,
                    'confianca' => (int) $c->confianca,
                    'origens'   => implode(', ', $c->origens ?? [$c->origem]),
                ])->all(),
                'meetings' => $lead->meetings->map(fn ($m) => [
                    'quando'    => $m->starts_at->setTimezone($timezone)->format('d/m H:i'),
                    'cancelada' => $m->status === 'cancelled',
                ])->all(),
                'drafts' => OutreachDraft::whereIn('status', ['generating', 'draft', 'failed'])->orderBy('id')->get()->map(fn (OutreachDraft $d) => [
                    'id'        => $d->id,
                    'status'    => $d->status,
                    'etapa'     => (int) $d->etapa,
                    'erro'      => $d->erro,
                    'indicacao' => (bool) $d->indicacao,
                    'angulo'    => $d->variante_escolhida,
                    'texto'     => $d->texto_final,
                    'variantes' => $d->variantes ?? [],
                    'dor'       => $d->dor_hipotese,
                ])->all(),
                'conversations' => Conversation::with(['messages' => fn ($q) => $q->orderBy('id')])->orderBy('id')->get()->map(function (Conversation $c) use ($region, $timezone) {
                    $last = $c->messages->last();
                    $pending = $last !== null
                        && $last->sender === 'lead'
                        && $last->automation_reply_state === null
                        && $c->status !== 'blocked'
                        && $c->botMayReply();

                    return [
                        'telefone'        => $c->telefone_e164 ?? $c->telefone,
                        'label'           => Phone::display($c->telefone_e164 ?? $c->telefone, $region),
                        'blocked'         => $c->status === 'blocked',
                        'automation_mode' => $c->automation_mode,
                        'awaiting_human'  => in_array($c->automation_mode, ['awaiting_human', 'human'], true),
                        'pending_reply'   => $pending,
                        'messages'        => $c->messages->map(fn ($m) => [
                            'id'     => $m->id,
                            'lead'   => $m->sender === 'lead',
                            'texto'  => $m->message,
                            'imagem' => $m->type === 'image' ? $m->media_url : null,
                            'status' => $m->status,
                            'hora'   => $m->created_at->setTimezone($timezone)->format('H:i'),
                        ])->all(),
                    ];
                })->all(),
                'cadence' => $enrollment ? ['status' => $enrollment->status, 'step' => (int) $enrollment->current_step] : null,
                'cost'    => (float) DB::table('api_usages')->sum('custo_usd'),
            ];
        });
    }

    public function reset(int $empresaId): void
    {
        $this->sandbox->delete($empresaId);
    }

    private function findConversation(string $phone): ?Conversation
    {
        return Conversation::where('telefone_e164', $phone)
            ->orWhere('telefone', $phone)
            ->latest('id')
            ->first();
    }

    private function pendingLeadMessage(Conversation $conversation): ?\App\Models\Message
    {
        $last = $conversation->messages()->latest('id')->first();
        if (!$last || $last->sender !== 'lead' || $last->automation_reply_state !== null) {
            return null;
        }

        return $last;
    }
}
