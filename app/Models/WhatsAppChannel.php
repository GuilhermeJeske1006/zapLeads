<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppChannel extends Model
{
    protected $table = 'whatsapp_channels';

    public const PROVIDER_WUAPI = 'wuapi';
    public const PROVIDER_TWILIO = 'twilio'; // legacy rows from before wuapi; they no longer send

    protected $fillable = [
        'empresa_id', 'provider', 'wuapi_account_id', 'status', 'disconnect_reason', 'last_connected_at', 'wuapi_updated_at',
        'nome', 'numero', 'is_default', 'ativo', 'limite_diario_prospeccao',
        'qualidade', 'limite_mensagens', 'sender_status', 'saude_verificada_em',
        'prospeccao_pausada_em', 'pausa_motivo', 'prospeccao_retomada_em',
    ];

    protected $casts = [
        'is_default'               => 'boolean',
        'ativo'                    => 'boolean',
        'limite_diario_prospeccao' => 'integer',
        'last_connected_at'        => 'datetime',
        'wuapi_updated_at'         => 'datetime',
        'saude_verificada_em'      => 'datetime',
        'prospeccao_pausada_em'    => 'datetime',
        'prospeccao_retomada_em'   => 'datetime',
    ];

    public function scopeSendable(Builder $query): void
    {
        $query->where('ativo', true)
            ->where('provider', self::PROVIDER_WUAPI)
            ->whereNotNull('wuapi_account_id');
    }

    /** Active and linked to a wuapi account. Whether the phone is online right now is wuapi's to say. */
    public function canSend(): bool
    {
        return $this->ativo
            && $this->provider === self::PROVIDER_WUAPI
            && $this->wuapi_account_id !== null;
    }

    /**
     * Only the official API (Twilio) limits free text to 24h after the contact's last message
     * and needs an approved template outside it. A linked device sends free text anytime.
     */
    public function hasSessionWindow(): bool
    {
        return $this->provider === self::PROVIDER_TWILIO;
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
