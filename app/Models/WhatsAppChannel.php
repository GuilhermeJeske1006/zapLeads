<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppChannel extends Model
{
    protected $table = 'whatsapp_channels';

    public const PROVIDER_WUZAPI = 'wuzapi';
    public const PROVIDER_TWILIO = 'twilio'; // legacy rows from before WuzAPI; they no longer send
    public const PROVIDER_CLOUD = 'whatsapp_cloud'; // official Meta WhatsApp Cloud API (opt-in adapter)

    /** Front desk, after-sales and people: never sends cold prospecting, whatever its limit says. */
    public const FUNCAO_OFICIAL = 'oficial';
    /** Runs a prospecting agent: first messages, follow-ups, scheduling. */
    public const FUNCAO_COMERCIAL = 'comercial';
    public const FUNCAO_SUPORTE = 'suporte';
    public const FUNCAO_VENDAS = 'vendas';
    public const FUNCOES_MANUAIS = [self::FUNCAO_SUPORTE, self::FUNCAO_VENDAS];
    public const FUNCOES = [self::FUNCAO_COMERCIAL, self::FUNCAO_VENDAS, self::FUNCAO_SUPORTE];

    protected $fillable = [
        'empresa_id', 'agent_id', 'provider', 'provider_account_id', 'provider_token', 'webhook_hmac_key',
        'status', 'disconnect_reason', 'last_connected_at',
        'profile_name', 'funcao', 'ultimo_webhook_em', 'assistente_nome',
        'nome', 'numero', 'handoff_whatsapp', 'is_default', 'ativo', 'limite_diario_prospeccao',
        'qualidade', 'limite_mensagens', 'sender_status', 'saude_verificada_em',
        'prospeccao_pausada_em', 'pausa_motivo', 'prospeccao_retomada_em',
    ];

    protected $attributes = [
        'funcao' => self::FUNCAO_COMERCIAL,
    ];

    protected static function booted(): void
    {
        // The official number has no prospecting capacity in the database, not only on the screen.
        static::saving(function (WhatsAppChannel $channel) {
            if (!$channel->isOfficial() && !in_array($channel->funcao, self::FUNCOES, true)) {
                $channel->funcao = self::FUNCAO_COMERCIAL;
            }
            if ($channel->isManual()) {
                $channel->agent_id = null;
                $channel->assistente_nome = null;
                $channel->is_default = false;
            }
            if (!$channel->isCommercial()) {
                $channel->limite_diario_prospeccao = 0;
            }
        });
    }

    /** Credentials of the WuzAPI instance: never in arrays, JSON or Livewire payloads. */
    protected $hidden = ['provider_token', 'webhook_hmac_key'];

    protected $casts = [
        'is_default'               => 'boolean',
        'ativo'                    => 'boolean',
        'limite_diario_prospeccao' => 'integer',
        'last_connected_at'        => 'datetime',
        'provider_token'           => 'encrypted',
        'webhook_hmac_key'         => 'encrypted',
        'saude_verificada_em'      => 'datetime',
        'prospeccao_pausada_em'    => 'datetime',
        'prospeccao_retomada_em'   => 'datetime',
        'ultimo_webhook_em'        => 'datetime',
    ];

    public function isManual(): bool
    {
        return in_array($this->funcao, self::FUNCOES_MANUAIS, true);
    }

    public function isCommercial(): bool
    {
        return $this->funcao === self::FUNCAO_COMERCIAL;
    }

    public function scopeAutomatable(Builder $query): void
    {
        $query->whereIn('funcao', [self::FUNCAO_OFICIAL, self::FUNCAO_COMERCIAL]);
    }

    public function scopeSendable(Builder $query): void
    {
        $query->where('ativo', true)
            ->whereIn('provider', [self::PROVIDER_WUZAPI, self::PROVIDER_CLOUD])
            ->whereNotNull('provider_account_id')
            ->whereNotNull('provider_token');
    }

    /** Sendable commercial numbers: the only ones cold prospecting may leave from. */
    public function scopeProspecting(Builder $query): void
    {
        $query->sendable()->where('funcao', self::FUNCAO_COMERCIAL);
    }

    /** A webhook from this number arrived: health reads how recent the last one is (written once a minute at most). */
    public function touchWebhook(): void
    {
        if ($this->ultimo_webhook_em?->gt(now()->subMinute())) {
            return;
        }

        $this->ultimo_webhook_em = now();
        static::whereKey($this->id)->update(['ultimo_webhook_em' => $this->ultimo_webhook_em]);
    }

    public function isOfficial(): bool
    {
        return $this->funcao === self::FUNCAO_OFICIAL;
    }

    /** May send cold prospecting right now: commercial, sendable, linked and not paused. */
    public function mayProspect(): bool
    {
        return $this->isCommercial() && $this->canSend() && !$this->isUnlinked() && !$this->isProspectingPaused();
    }

    /** Active and with a sendable provider (WuzAPI or official WhatsApp Cloud API). */
    public function canSend(): bool
    {
        return $this->ativo
            && in_array($this->provider, [self::PROVIDER_WUZAPI, self::PROVIDER_CLOUD], true)
            && $this->provider_account_id !== null
            && $this->provider_token !== null;
    }

    /** WuzAPI last said the phone isn't linked. A null status was never read: not held against it. */
    public function isUnlinked(): bool
    {
        return in_array($this->status, ['disconnected', 'qr_ready', 'initializing'], true);
    }

    /**
     * Only the official API (Twilio) limits free text to 24h after the contact's last message
     * and needs an approved template outside it. A linked device sends free text anytime.
     */
    public function hasSessionWindow(): bool
    {
        return in_array($this->provider, [self::PROVIDER_TWILIO, self::PROVIDER_CLOUD], true);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'whatsapp_channel_id');
    }

    /** No cold outreach leaves this number until the user resumes it (ChannelHealthService). */
    public function isProspectingPaused(): bool
    {
        return $this->prospeccao_pausada_em !== null;
    }
}
