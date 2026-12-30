<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\WhatsAppChannel;

class Empresa extends Model
{
    use HasFactory;

    public const PANEL_FONTS = [
        'Inter' => 'Inter, ui-sans-serif, system-ui, sans-serif',
        'Arial' => 'Arial, Helvetica, sans-serif',
        'Georgia' => 'Georgia, ui-serif, serif',
    ];

    protected $fillable = [
        'user_id',
        'nome',
        'whatsapp',
        'endereco',
        'cidade',
        'country',
        'timezone',
        'currency',
        'locale',
        'latitude',
        'longitude',
        'raio_atendimento',
        'slug',
        'logo',
        'painel_cor_primaria',
        'painel_cor_fundo',
        'painel_fonte',
        'ativo',
        'descricao_empresa',
        'tipo_cliente_alvo',
        'bot_ativo',
        'bot_horario_inicio',
        'bot_horario_fim',
        'bot_espera_min_seg',
        'bot_espera_max_seg',
        'bot_fluxo_completo_ia',
        'ai_persona',
        'anthropic_api_key',
        'nome_vendedor',
        'prospeccao_envio_automatico',
        'indicacao_envio_automatico',
        'oferta_principal',
        'problema_que_resolve',
        'diferencial',
        'provas_sociais',
        'oferta_de_entrada',
        'segmentos_excluidos',
        'contexto_comercial',
        'abordagens_segmento',
        'link_teste',
        'link_contratacao',
        'links_permitidos',
        'piloto_ativo',
        'piloto_abordagens_dia',
        'piloto_buscas_dia',
        'piloto_gasto_dia_usd',
        'piloto_ultima_execucao_at',
        'piloto_ativado_at',
        'piloto_ultimo_sucesso_at',
        'operacao_pausada_at',
        'piloto_ultimo_resumo_at',
        'piloto_resumo_frequencia',
        'piloto_atendimento_dia_usd',
        'piloto_retorno_bot_horas',
        'notificar_dono_whatsapp',
        'notificar_dono_telefone',
        'silencio_cutucar_min',
        'silencio_avisar_min',
        'agent_engine_ativo',
        'agent_prospecting_ativo',
        'playbook_prospeccao',
        'razao_social',
        'cnpj',
        'email_privacidade',
        'url_privacidade',
    ];

    protected $hidden = [
        'anthropic_api_key',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'anthropic_api_key' => 'encrypted',
        'playbook_prospeccao' => 'array',
        'prospeccao_envio_automatico' => 'boolean',
        'indicacao_envio_automatico' => 'boolean',
        // Set only by AutopilotPanel::alternarLegitimoInteresse (who and when are the record).
        'legitimo_interesse_em' => 'datetime',
        'provas_sociais' => 'array',
        'contexto_comercial' => 'array',
        'abordagens_segmento' => 'array',
        'links_permitidos' => 'array',
        'piloto_ativo' => 'boolean',
        'piloto_abordagens_dia' => 'integer',
        'piloto_buscas_dia' => 'integer',
        'piloto_gasto_dia_usd' => 'float',
        'piloto_ultima_execucao_at' => 'datetime',
        'piloto_ativado_at' => 'datetime',
        'piloto_ultimo_sucesso_at' => 'datetime',
        'operacao_pausada_at' => 'datetime',
        'piloto_ultimo_resumo_at' => 'datetime',
        'piloto_atendimento_dia_usd' => 'float',
        'piloto_retorno_bot_horas' => 'integer',
        'notificar_dono_whatsapp' => 'boolean',
        'silencio_cutucar_min' => 'integer',
        'silencio_avisar_min' => 'integer',
        'bot_espera_min_seg' => 'integer',
        'bot_espera_max_seg' => 'integer',
        'bot_fluxo_completo_ia' => 'boolean',
        'agent_engine_ativo' => 'boolean',
        'agent_prospecting_ativo' => 'boolean',
    ];

    protected $attributes = [
        'country'  => 'BR',
        'timezone' => 'America/Sao_Paulo',
        'currency' => 'BRL',
        'locale'   => 'pt_BR',
        // The database defaults, so a model just created reads them too.
        'piloto_ativo'              => false,
        'piloto_abordagens_dia'     => 10,
        'piloto_buscas_dia'         => 2,
        'piloto_gasto_dia_usd'      => 2,
        'piloto_resumo_frequencia' => 'daily',
        'piloto_atendimento_dia_usd' => 1,
        'piloto_retorno_bot_horas' => 0,
        'notificar_dono_whatsapp' => false,
        'silencio_cutucar_min' => 15,
        'silencio_avisar_min' => 60,
        'agent_engine_ativo' => false,
        'agent_prospecting_ativo' => false,
        'bot_fluxo_completo_ia' => false,
    ];

    public static array $countryDefaults = [
        'BR' => ['timezone' => 'America/Sao_Paulo', 'currency' => 'BRL', 'locale' => 'pt_BR'],
        'AR' => ['timezone' => 'America/Argentina/Buenos_Aires', 'currency' => 'ARS', 'locale' => 'es'],
    ];

    public function currencySymbol(): string
    {
        return match ($this->currency) {
            'ARS' => '$',
            default => 'R$',
        };
    }

    /**
     * Seconds the bot waits before answering an inbound message, so multi-message bursts are read
     * as one turn. Null columns inherit the global defaults in config/services.php.
     *
     * @return array{0: int, 1: int} [minSeconds, maxSeconds]
     */
    public function replyDelayRangeSeconds(): array
    {
        $min = $this->bot_espera_min_seg !== null
            ? max(0, (int) $this->bot_espera_min_seg)
            : max(0, (int) config('services.bot.reply_delay_min', 120));
        $max = $this->bot_espera_max_seg !== null
            ? max(0, (int) $this->bot_espera_max_seg)
            : max(0, (int) config('services.bot.reply_delay_max', 300));

        return [$min, max($min, $max)];
    }

    public function randomReplyDelaySeconds(): int
    {
        return random_int(...$this->replyDelayRangeSeconds());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(EmpresaUser::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'empresa_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    public function quota(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TenantQuota::class);
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function salesMaterials()
    {
        return $this->hasMany(SalesMaterial::class);
    }

    public function autopilotEvents(): HasMany
    {
        return $this->hasMany(AutopilotEvent::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function sequences(): HasMany
    {
        return $this->hasMany(Sequence::class);
    }

    public function whatsappChannels(): HasMany
    {
        return $this->hasMany(WhatsAppChannel::class);
    }

    public function whatsappTemplates(): HasMany
    {
        return $this->hasMany(WhatsAppTemplate::class);
    }

    public function outreachDrafts(): HasMany
    {
        return $this->hasMany(OutreachDraft::class);
    }

    public function outreachAttempts(): HasMany
    {
        return $this->hasMany(OutreachAttempt::class);
    }

    public function prospectingSearches(): HasMany
    {
        return $this->hasMany(ProspectingSearch::class);
    }

    /** The channel messages leave through when nothing picks one: active and with a WuzAPI instance. */
    public function defaultChannel(): ?WhatsAppChannel
    {
        return $this->whatsappChannels()
            ->automatable()->sendable()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /** Null without a logo: the screens show the initial or an icon instead. */
    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo ? asset('storage/' . $this->logo) : null;
    }

    protected static function booted(): void
    {
        static::saving(function (self $empresa): void {
            if (!$empresa->isDirty('anthropic_api_key')) {
                return;
            }

            $raw = $empresa->anthropic_api_key;
            if (!is_string($raw) || trim($raw) === '') {
                $empresa->attributes['anthropic_api_key'] = null;

                return;
            }

            $trimmed = trim($raw);
            if ($trimmed !== $raw) {
                $empresa->anthropic_api_key = $trimmed;
            }
        });
    }

    public function hasCustomAnthropicApiKey(): bool
    {
        $key = $this->anthropic_api_key;

        return is_string($key) && trim($key) !== '';
    }

    public function resolvedAnthropicApiKey(): ?string
    {
        return app(\App\Services\Anthropic\AnthropicKeyResolver::class)->forEmpresa($this);
    }

    /** Safe masked preview of the company's own key for UI display; never exposes the full secret. */
    public function maskedAnthropicApiKey(): ?string
    {
        if (!$this->hasCustomAnthropicApiKey()) {
            return null;
        }

        $key = trim((string) $this->anthropic_api_key);
        $len = strlen($key);
        if ($len <= 8) {
            return str_repeat('•', max(4, $len));
        }

        $prefixLen = str_starts_with($key, 'sk-ant-') ? 10 : 4;
        $prefixLen = min($prefixLen, max(2, $len - 6));

        return substr($key, 0, $prefixLen) . '••••' . substr($key, -4);
    }
}
