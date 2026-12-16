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

    protected $fillable = [
        'empresa_id', 'agent_id', 'provider', 'provider_account_id', 'provider_token', 'webhook_hmac_key',
        'status', 'disconnect_reason', 'last_connected_at',
        'profile_name',
        'nome', 'numero', 'handoff_whatsapp', 'is_default', 'ativo', 'limite_diario_prospeccao',
        'qualidade', 'limite_mensagens', 'sender_status', 'saude_verificada_em',
        'prospeccao_pausada_em', 'pausa_motivo', 'prospeccao_retomada_em',
    ];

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
    ];

    public function scopeSendable(Builder $query): void
    {
        $query->where('ativo', true)
            ->whereIn('provider', [self::PROVIDER_WUZAPI, self::PROVIDER_CLOUD])
            ->whereNotNull('provider_account_id')
            ->whereNotNull('provider_token');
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
        return $this->hasMany(Conversation::class);
    }

    /** No cold outreach leaves this number until the user resumes it (ChannelHealthService). */
    public function isProspectingPaused(): bool
    {
        return $this->prospeccao_pausada_em !== null;
    }
}
