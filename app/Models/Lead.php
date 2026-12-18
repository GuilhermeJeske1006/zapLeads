<?php

namespace App\Models;

use App\Support\Endereco;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Lead extends Model
{
    use HasFactory;

    public function outreachDrafts(): HasMany
    {
        return $this->hasMany(OutreachDraft::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(LeadMilestone::class);
    }

    protected $fillable = [
        'empresa_id',
        'prospecting_search_id',
        'nome',
        'telefone',
        'telefone_e164',
        'source',
        'external_source',
        'external_id',
        'latitude',
        'longitude',
        'cidade',
        'endereco',
        'website',
        'distancia_km',
        'is_nearby',
        'lead_score',
        'status',
        'opted_out_at',
        'ai_insights',
        'cnpj',
        'cnpj_site',
        'cnpj_match_status',
        'cnpj_match_metodo',
        'cnpj_match_score',
        'cnpj_candidatos',
        'is_mei',
        'natureza_juridica',
        'descartado_em',
        'estrategia',
        'razao_social',
        'decisor_nome',
        'decisor_cargo',
        'porte',
        'data_abertura',
        'situacao_cadastral',
        'instagram',
        'email',
        'business_status',
        'horario_funcionamento',
        'enrichment_status',
        'enriched_at',
        'contact_confidence',
        'dossie',
        'memoria',
        'memoria_atualizada_em',
        'dono_confirmado_em',
        'reuniao_quando',
        'reuniao_combinada_em',
        'canal_responsavel_id',
        'atribuido_em',
        'ponte_codigo',
        'jornada_estado',
        'jornada_motivo',
        'jornada_desde',
        'proxima_acao',
        'proxima_acao_em',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'distancia_km' => 'float',
        'is_nearby' => 'boolean',
        'opted_out_at' => 'datetime',
        'ai_insights' => 'array',
        'data_abertura' => 'date',
        'horario_funcionamento' => 'array',
        'enriched_at' => 'datetime',
        'contact_confidence' => 'integer',
        'dossie' => 'array',
        'memoria' => 'array',
        'memoria_atualizada_em' => 'datetime',
        'cnpj_match_score' => 'integer',
        'cnpj_candidatos' => 'array',
        'is_mei' => 'boolean',
        'descartado_em' => 'datetime',
        'dono_confirmado_em' => 'datetime',
        'reuniao_combinada_em' => 'datetime',
        'atribuido_em' => 'datetime',
        'jornada_desde' => 'datetime',
        'proxima_acao_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        // telefone keeps what the user/source typed; telefone_e164 is what we match and send to.
        static::saving(function (Lead $lead) {
            if ($lead->isDirty('telefone') && !$lead->isDirty('telefone_e164')) {
                $lead->telefone_e164 = Phone::canonical($lead->telefone, $lead->empresa?->country ?? 'BR');
            }

            // Personal data of discarded leads is purged after a while (leads:purge-discarded).
            if ($lead->isDirty('status')) {
                $lead->descartado_em = $lead->status === 'descartado' ? ($lead->descartado_em ?? now()) : null;
            }
        });
    }

    public function isOptedOut(): bool
    {
        return $this->opted_out_at !== null;
    }

    /** The lead's own city, from its address. `cidade` is the city of the search that found it. */
    public function municipio(): ?string
    {
        return Endereco::forLead($this->endereco, $this->cidade)->municipio ?: ($this->cidade ?: null);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** The commercial number responsible for this lead (LeadAssignmentService). */
    public function canalResponsavel(): BelongsTo
    {
        return $this->belongsTo(WhatsAppChannel::class, 'canal_responsavel_id');
    }

    public function prospectingSearch(): BelongsTo
    {
        return $this->belongsTo(ProspectingSearch::class, 'prospecting_search_id');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(Meeting::class);
    }

    public function openTasks(): HasMany
    {
        return $this->hasMany(OpportunityTask::class)->where('status', 'open')
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_at')->orderBy('id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(LeadContact::class);
    }

    public function socios(): HasMany
    {
        return $this->hasMany(LeadSocio::class);
    }

    /** Where the lead's own phone came from, as a contact origem: the search provider, or typed by hand. */
    public function phoneOrigin(): string
    {
        if ($this->external_source === 'receita') {
            return $this->is_mei ? 'cnpj_receita_mei' : 'cnpj_receita';
        }
        return $this->external_source ?: 'manual';
    }

    /** The contact enrichment picked as the lead's WhatsApp (its value is leads.telefone). */
    public function primaryContact(): HasOne
    {
        return $this->hasOne(LeadContact::class)->where('is_primary', true);
    }

    /** Enriched and no contact reached the minimum: only a call or the user's own WhatsApp. */
    public function lacksProbableWhatsApp(): bool
    {
        return in_array($this->enrichment_status, ['done', 'partial'], true)
            && $this->contact_confidence !== null
            && $this->contact_confidence < LeadContact::minWhatsAppConfidence();
    }

    /** Enriched: the primary contact reached the minimum confidence. Not yet: a mobile number by the numbering plan. */
    public function hasProbableWhatsApp(): bool
    {
        if (in_array($this->enrichment_status, ['done', 'partial'], true) && $this->contact_confidence !== null) {
            return $this->contact_confidence >= LeadContact::minWhatsAppConfidence();
        }

        return $this->telefone_e164 !== null && Phone::isLikelyWhatsApp($this->telefone_e164);
    }

    /** "Lead qualificado" (metrics, cost per qualified lead): fits the ideal customer and probably has WhatsApp. */
    public function isQualified(): bool
    {
        return $this->fitScore() >= (int) config('costs.qualified_min_fit', 70) && $this->hasProbableWhatsApp();
    }

    /** How well the lead matches the ideal customer (AI, 0-100); lead_score also weighs contact, pain and distance. */
    public function fitScore(): int
    {
        return (int) ($this->ai_insights['match_score'] ?? 0);
    }

    public function outreachAttempts(): HasMany
    {
        return $this->hasMany(OutreachAttempt::class);
    }

    /** How sure we are that decisor_nome runs the business: registry data 80, a web page 50. */
    public function decisorConfianca(): ?int
    {
        if (trim((string) $this->decisor_nome) === '') {
            return null;
        }

        return isset($this->dossie['decisor_fonte']) ? 50 : 80;
    }

    /** First name to greet the decision maker by, only when we trust it (60+). */
    public function primeiroNomeDecisor(): ?string
    {
        if (($this->decisorConfianca() ?? 0) < 60) {
            return null;
        }

        return explode(' ', trim($this->decisor_nome))[0];
    }

    /** The sales funnel, in order. Labels live in lang (messages.status_*). */
    public const STATUSES = [
        'novo'       => ['color' => 'gray'],
        'abordado'   => ['color' => 'blue'],
        'respondeu'  => ['color' => 'yellow'],
        'reuniao'    => ['color' => 'violet'],
        'proposta'   => ['color' => 'sky'],
        'convertido' => ['color' => 'green'],
        'descartado' => ['color' => 'red'],
    ];

    public static function statusLabel(?string $status): string
    {
        return __('messages.status_' . (array_key_exists((string) $status, self::STATUSES) ? $status : 'novo'));
    }

    /** Badge/select classes for a status. */
    public static function statusClasses(?string $status): string
    {
        return match (self::STATUSES[$status]['color'] ?? 'gray') {
            'blue'   => 'bg-blue-500/15 text-blue-300 border-blue-500/30',
            'yellow' => 'bg-yellow-500/15 text-yellow-300 border-yellow-500/30',
            'violet' => 'bg-violet-500/15 text-violet-300 border-violet-500/30',
            'sky'    => 'bg-sky-500/15 text-sky-300 border-sky-500/30',
            'green'  => 'bg-green-500/15 text-green-300 border-green-500/30',
            'red'    => 'bg-red-500/15 text-red-300 border-red-500/30',
            default  => 'bg-gray-700/50 text-gray-300 border-gray-600',
        };
    }

    /** A message reached the lead (API, the user's WhatsApp, a sequence): "novo" moves to "abordado". */
    public function markApproached(): void
    {
        if (($this->status ?? 'novo') === 'novo') {
            $this->update(['status' => 'abordado']);
        }
    }

    /** The lead wrote back: early funnel statuses move to "respondeu", later ones are kept. */
    public function markReplied(): void
    {
        if (in_array($this->status ?? 'novo', ['novo', 'abordado'], true)) {
            $this->update(['status' => 'respondeu']);
        }
    }

    public function getScoreLabelAttribute(): string
    {
        return match (true) {
            $this->lead_score >= 80 => 'hot',
            $this->lead_score >= 50 => 'warm',
            default => 'cold',
        };
    }
}
