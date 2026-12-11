<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadMilestone extends Model
{
    public $timestamps = false;

    protected $fillable = ['empresa_id', 'lead_id', 'stage', 'reached_at', 'evidence', 'recorded_by'];

    protected $casts = ['reached_at' => 'datetime'];

    public static function record(Lead $lead, string $stage, ?\DateTimeInterface $at = null, ?string $evidence = null, ?int $actorId = null): self
    {
        return static::firstOrCreate(['lead_id' => $lead->id, 'stage' => $stage], [
            'empresa_id' => $lead->empresa_id, 'reached_at' => $at ?? now(),
            'evidence' => $evidence, 'recorded_by' => $actorId,
        ]);
    }
}
