<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Inbox row of a signed external event (Veddi webhook): stored once per event id, processed on the queue. */
class IntegrationEvent extends Model
{
    public const RECEIVED = 'recebido';
    public const PROCESSED = 'processado';
    public const IGNORED = 'ignorado';
    public const FAILED = 'falhou';

    protected $fillable = [
        'empresa_id', 'provedor', 'event_id', 'evento', 'schema_version', 'external_company_id',
        'occurred_at', 'payload', 'status', 'erro', 'processed_at',
    ];

    protected $hidden = ['payload'];

    protected $casts = [
        // Customer data (names, phones): encrypted at rest.
        'payload' => 'encrypted:array',
        'occurred_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
