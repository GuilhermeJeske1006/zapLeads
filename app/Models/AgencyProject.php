<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyProject extends Model
{
    public const DRAFT = 'draft';
    public const REVIEW = 'review';
    public const TESTED = 'tested';
    public const READY = 'ready';
    public const PILOT = 'pilot';
    public const ACTIVE = 'active';

    protected $fillable = [
        'empresa_id', 'status', 'template_slug', 'domain_required', 'tested_version_id',
        'tested_configuration', 'tested_at', 'pilot_channel_id', 'pilot_contact_hash',
        'pilot_started_at', 'activated_at', 'briefing_notes',
    ];

    protected $casts = [
        'domain_required' => 'bool',
        'tested_at' => 'datetime',
        'pilot_started_at' => 'datetime',
        'activated_at' => 'datetime',
        'briefing_notes' => 'array',
    ];

    protected $hidden = ['pilot_contact_hash'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
