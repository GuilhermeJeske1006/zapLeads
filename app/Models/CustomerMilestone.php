<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A confirmed fact in a Veddi customer's journey; one row per kind (earliest occurrence kept). */
class CustomerMilestone extends Model
{
    public const TRIAL = 'trial_iniciado';
    public const ACTIVATED = 'assinatura_ativada';
    public const CANCELLED = 'assinatura_cancelada';
    public const MENU = 'cardapio_publicado';
    public const FIRST_ORDER = 'primeiro_pedido';
    public const WELCOME_SENT = 'boas_vindas_enviada';
    public const FIRST_ORDER_SENT = 'primeiro_pedido_comentado';
    /** onboarding.step_completed: "onboarding:{step}". */
    public const ONBOARDING_PREFIX = 'onboarding:';

    protected $fillable = ['empresa_id', 'veddi_cliente_id', 'marco', 'referencia', 'occurred_at', 'integration_event_id'];

    protected $casts = ['occurred_at' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(VeddiCliente::class, 'veddi_cliente_id');
    }
}
