<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An external calendar the agenda reads busy times from and writes meetings to: the empresa's
 * own (seller_id null) or one seller's. Tokens are encrypted and never leave the server.
 */
class CalendarConnection extends Model
{
    public const GOOGLE = 'google';

    public const ATIVO = 'ativo';
    public const ERRO = 'erro';
    public const REVOGADO = 'revogado';

    protected $fillable = [
        'empresa_id', 'seller_id', 'provedor', 'conta_email', 'calendar_id', 'access_token', 'refresh_token',
        'token_expira_em', 'status', 'ultimo_erro', 'freebusy_em',
    ];

    protected $attributes = [
        'provedor'    => self::GOOGLE,
        'calendar_id' => 'primary',
        'status'      => self::ATIVO,
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = [
        'access_token'    => 'encrypted',
        'refresh_token'   => 'encrypted',
        'token_expira_em' => 'datetime',
        'freebusy_em'     => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function scopeUsable(Builder $query): void
    {
        $query->where('status', '!=', self::REVOGADO)->whereNotNull('refresh_token');
    }

    /** The connection for the empresa's own agenda ($seller null) or one seller's. */
    public static function for(Empresa|int $empresa, Seller|int|null $seller = null): ?self
    {
        $empresaId = $empresa instanceof Empresa ? $empresa->id : $empresa;
        $sellerId = $seller instanceof Seller ? $seller->id : $seller;

        return static::usable()->where('empresa_id', $empresaId)->where('provedor', self::GOOGLE)
            ->when($sellerId, fn ($q) => $q->where('seller_id', $sellerId), fn ($q) => $q->whereNull('seller_id'))
            ->latest('id')->first();
    }
}
