<?php

namespace App\Services\Simulator;

use App\Jobs\AutoRespondJob;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\Lead;
use App\Models\OutreachDraft;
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
 * One prospect, from the first message to the handover, through the same services production uses:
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
    public function start(Empresa $empresa, array $profile, array $lead, ?int $channelId = null): void
    {
        $attributes = $empresa->getAttributes();
        unset($attributes['id'], $attributes['user_id'], $attributes['slug']);
        $attributes = array_merge($attributes, array_intersect_key($profile, array_flip(self::PROFILE_FIELDS)), [
            'bot_ativo'                   => true,
            'bot_horario_inicio'          => null,
            'bot_horario_fim'             => null,
            'piloto_ativo'                => false,
            'prospeccao_envio_automatico' => false,
            'notificar_dono_whatsapp'     => false,
            // Pausing the real operation must not block a simulation: nothing here is ever sent.
            'operacao_pausada_at'         => null,
        ]);

        // The real images (rows only; the files are read from where they are).
        $materials = $empresa->salesMaterials()->where('ativo', true)->get()
            ->map(fn ($m) => $m->getAttributes())->all();

        // Published prospecting agents and the active knowledge bases they reference, so simulations
        // with agent_prospecting_ativo run the real published agent instead of halting as unavailable.
        $agentBundle = $this->snapshotProspectingAgents($empresa);

        $assistant = $channelId ? $empresa->whatsappChannels()->prospecting()->findOrFail($channelId)->assistente_nome : null;
        $destinations = $empresa->whatsappChannels()->sendable()
            ->whereIn('funcao', [...WhatsAppChannel::FUNCOES_MANUAIS, WhatsAppChannel::FUNCAO_OFICIAL])
            ->orderBy('id')->get()->reject(fn ($channel) => $channel->isUnlinked() || !$channel->numero)
            ->unique('funcao')->pluck('assistente_nome', 'funcao')->all();

        // The playbook is bound to a real channel's id; in the sandbox that channel is the fake one.
        $playbookChannel = $empresa->playbook_prospeccao['canal_id'] ?? null;
        $remap = $playbookChannel !== null && ($channelId === null || $channelId === (int) $playbookChannel);
        if ($remap && $channelId === null) {
            $assistant = $empresa->whatsappChannels()->whereKey($playbookChannel)->value('assistente_nome');
        }

        $this->sandbox->create($empresa->id);
        $this->sandbox->run($empresa->id, function () use ($attributes, $lead, $materials, $agentBundle, $assistant, $destinations, $remap) {
            $userId = DB::table('users')->insertGetId([
                'name' => 'Simulador', 'email' => 'simulador@sandbox.invalid', 'password' => Str::random(40),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('empresas')->insert([...$attributes, 'user_id' => $userId]);
            $empresaId = DB::table('empresas')->value('id');
            foreach ($materials as $material) {
                DB::table('sales_materials')->insert([...$material, 'empresa_id' => $empresaId]);
            }
            $this->seedProspectingAgents($empresaId, $agentBundle);

            $empresa = Empresa::query()->firstOrFail();
            $simulated = WhatsAppChannel::create([
                'empresa_id' => $empresa->id, 'nome' => 'Simulador', 'numero' => self::CHANNEL_PHONE,
                'funcao' => WhatsAppChannel::FUNCAO_COMERCIAL, 'assistente_nome' => $assistant,
                'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => 'simulador',
                'provider_token' => 'simulador', 'webhook_hmac_key' => 'simulador', 'status' => 'connected',
                'is_default' => true, 'ativo' => true, 'limite_diario_prospeccao' => 1000,
            ]);

            if ($remap) {
                $empresa->forceFill(['playbook_prospeccao' => [...$empresa->playbook_prospeccao, 'canal_id' => $simulated->id]])->save();
            }

            foreach ($destinations as $role => $name) {
                $this->destinationChannel($empresa, $role, $name);
            }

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

    /** The empresa's official number, for the team the bot knows about. Sandbox only. */
    private function destinationChannel(Empresa $empresa, string $role, ?string $assistant): void
    {
        $number = match ($role) {
            WhatsAppChannel::FUNCAO_VENDAS => '+5547900000003',
            WhatsAppChannel::FUNCAO_SUPORTE => '+5547900000004',
            default => '+5547900000002',
        };
        WhatsAppChannel::firstOrCreate(['empresa_id' => $empresa->id, 'funcao' => $role], [
            'nome' => ucfirst($role), 'assistente_nome' => $assistant, 'numero' => $number, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => $role, 'provider_token' => $role, 'webhook_hmac_key' => $role,
            'status' => 'connected', 'ativo' => true, 'is_default' => false,
        ]);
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
                WhatsAppChannel::find($this->findConversation($phone)?->whatsapp_channel_id)
                    ?? WhatsAppChannel::prospecting()->firstOrFail(),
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
            $lead = Lead::with('contacts')->first();
            if (!$lead) {
                return null;
            }
            $empresa = Empresa::query()->firstOrFail();
            $timezone = $empresa->timezone ?: config('app.timezone');
            $region = $empresa->country ?? 'BR';
            $enrollment = SequenceEnrollment::latest('id')->first();

            return [
                'sent' => OutreachDraft::where('status', 'sent')->exists(),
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

    /**
     * Reads the tenant's active published prospecting agents and the active knowledge bases
     * they reference before entering the sandbox database.
     *
     * @return array{
     *     agents: list<array{agent: array<string, mixed>, version: array<string, mixed>, config: array<string, mixed>}>,
     *     knowledge_bases: list<array<string, mixed>>,
     *     documents: list<array<string, mixed>>,
     *     chunks: list<array<string, mixed>>,
     * }
     */
    private function snapshotProspectingAgents(Empresa $empresa): array
    {
        $agents = [];
        $kbIds = [];

        foreach ($empresa->agents()
            ->where('tipo', Agent::TIPO_PROSPECCAO)
            ->where('ativo', true)
            ->whereNotNull('published_version_id')
            ->orderBy('id')
            ->get() as $agent) {
            $version = $agent->publishedVersion();
            if (!$version) {
                continue;
            }

            $config = is_array($version->config) ? $version->config : [];
            $agents[] = [
                'agent'   => $agent->getAttributes(),
                'version' => $version->getAttributes(),
                'config'  => $config,
            ];

            foreach ((array) ($config['base_conhecimento_ids'] ?? []) as $kbId) {
                $kbId = (int) $kbId;
                if ($kbId > 0) {
                    $kbIds[$kbId] = $kbId;
                }
            }
        }

        if ($kbIds === []) {
            return ['agents' => $agents, 'knowledge_bases' => [], 'documents' => [], 'chunks' => []];
        }

        $knowledgeBases = KnowledgeBase::where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->whereIn('id', array_values($kbIds))
            ->orderBy('id')
            ->get()
            ->map(fn (KnowledgeBase $kb) => $kb->getAttributes())
            ->all();

        $copiedKbIds = array_column($knowledgeBases, 'id');
        if ($copiedKbIds === []) {
            return ['agents' => $agents, 'knowledge_bases' => [], 'documents' => [], 'chunks' => []];
        }

        $documents = Document::where('empresa_id', $empresa->id)
            ->whereIn('knowledge_base_id', $copiedKbIds)
            ->where('status', Document::STATUS_INDEXED)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('id')
            ->get()
            ->map(fn (Document $doc) => $doc->getAttributes())
            ->all();

        $copiedDocIds = array_column($documents, 'id');
        $chunks = $copiedDocIds === []
            ? []
            : DocumentChunk::where('empresa_id', $empresa->id)
                ->whereIn('document_id', $copiedDocIds)
                ->orderBy('id')
                ->get()
                ->map(fn (DocumentChunk $chunk) => $chunk->getAttributes())
                ->all();

        return [
            'agents'          => $agents,
            'knowledge_bases' => $knowledgeBases,
            'documents'       => $documents,
            'chunks'          => $chunks,
        ];
    }

    /**
     * @param array{
     *     agents: list<array{agent: array<string, mixed>, version: array<string, mixed>, config: array<string, mixed>}>,
     *     knowledge_bases: list<array<string, mixed>>,
     *     documents: list<array<string, mixed>>,
     *     chunks: list<array<string, mixed>>,
     * } $bundle
     */
    private function seedProspectingAgents(int $empresaId, array $bundle): void
    {
        $kbIdMap = [];
        foreach ($bundle['knowledge_bases'] as $kb) {
            $oldKbId = (int) $kb['id'];
            unset($kb['id']);
            $kbIdMap[$oldKbId] = DB::table('knowledge_bases')->insertGetId([
                ...$kb,
                'empresa_id' => $empresaId,
            ]);
        }

        $docIdMap = [];
        foreach ($bundle['documents'] as $doc) {
            $oldDocId = (int) $doc['id'];
            $oldKbId = (int) $doc['knowledge_base_id'];
            if (!isset($kbIdMap[$oldKbId])) {
                continue;
            }
            unset($doc['id']);
            $docIdMap[$oldDocId] = DB::table('documents')->insertGetId([
                ...$doc,
                'empresa_id'        => $empresaId,
                'knowledge_base_id' => $kbIdMap[$oldKbId],
            ]);
        }

        $chunkRows = [];
        foreach ($bundle['chunks'] as $chunk) {
            $oldDocId = (int) $chunk['document_id'];
            $oldKbId = (int) $chunk['knowledge_base_id'];
            if (!isset($docIdMap[$oldDocId], $kbIdMap[$oldKbId])) {
                continue;
            }
            unset($chunk['id']);
            $chunkRows[] = [
                ...$chunk,
                'empresa_id'        => $empresaId,
                'knowledge_base_id' => $kbIdMap[$oldKbId],
                'document_id'       => $docIdMap[$oldDocId],
            ];
        }
        foreach (array_chunk($chunkRows, 100) as $batch) {
            DB::table('document_chunks')->insert($batch);
        }

        foreach ($bundle['agents'] as $entry) {
            $agentRow = $entry['agent'];
            unset($agentRow['id']);
            $newAgentId = DB::table('agents')->insertGetId([
                ...$agentRow,
                'empresa_id'           => $empresaId,
                'published_version_id' => null,
            ]);

            $config = $entry['config'];
            if (isset($config['base_conhecimento_ids'])) {
                $config['base_conhecimento_ids'] = array_values(array_filter(
                    array_map(fn ($id) => $kbIdMap[(int) $id] ?? null, (array) $config['base_conhecimento_ids']),
                    fn ($id) => $id !== null,
                ));
            }

            $versionRow = $entry['version'];
            unset($versionRow['id']);
            $newVersionId = DB::table('agent_versions')->insertGetId([
                ...$versionRow,
                'agent_id'   => $newAgentId,
                'empresa_id' => $empresaId,
                'config'     => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);

            DB::table('agents')->where('id', $newAgentId)->update([
                'published_version_id' => $newVersionId,
            ]);
        }
    }
}
