<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a conversation showed about one source of a lead's number: it led to the owner ("dono",
 * the profile name matched the registry) or to the company ("empresa", the number passed the
 * owner's contact on). Read by leads:contact-sources to tune config/enrichment.php.
 */
class LeadContactOutcome extends Model
{
    public const DONO = 'dono';
    public const EMPRESA = 'empresa';

    protected $fillable = [
        'empresa_id',
        'lead_id',
        'lead_contact_id',
        'origem',
        'resultado',
        'confianca',
    ];

    protected $casts = [
        'confianca' => 'integer',
    ];

    /** Records every source of $contact as having led to $resultado; the owner wins over a guess made earlier. */
    public static function record(LeadContact $contact, string $resultado): void
    {
        foreach ($contact->origens ?: [$contact->origem] as $origem) {
            $outcome = self::firstOrNew(['lead_contact_id' => $contact->id, 'origem' => $origem]);

            if (!$outcome->exists || $resultado === self::DONO) {
                $outcome->fill([
                    'empresa_id' => $contact->empresa_id,
                    'lead_id'    => $contact->lead_id,
                    'resultado'  => $resultado,
                    'confianca'  => $outcome->exists ? $outcome->confianca : $contact->confianca,
                ])->save();
            }
        }
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
