<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message to a prospect, reviewed before it goes out: the first one (etapa 0, written in three
 * angles to pick from, or to the contact the lead's team passed on when indicacao) or a follow-up
 * of the cold cadence (etapa 1..n).
 *
 * generating → draft → approved (scheduled on the channel) → sent, or skipped / failed.
 */
class OutreachDraft extends Model
{
    /** Still in the review queue: a lead gets one of these at a time. */
    public const PENDING = ['generating', 'draft', 'approved'];

    protected $fillable = [
        'empresa_id',
        'lead_id',
        'whatsapp_channel_id',
        'variantes',
        'variante_escolhida',
        'texto_final',
        'status',
        'erro',
        'scheduled_for',
        'sent_at',
        'etapa',
        'dor_hipotese',
        'sequence_enrollment_id',
        'indicacao',
        'manual',
        'primeiro_contato_chave',
    ];

    protected $attributes = [
        'etapa'     => 0,
        'indicacao' => false,
        'manual'    => false,
    ];

    protected $casts = [
        'etapa'         => 'integer',
        'indicacao'     => 'boolean',
        'manual'        => 'boolean',
        'variantes'     => 'array',
        'scheduled_for' => 'datetime',
        'sent_at'       => 'datetime',
    ];

    protected static function booted(): void
    {
        // One cold first message per number in the queue at a time, held by the database: two workers
        // can't both queue one. Sending, skipping or failing frees the key; a number already reached
        // is refused by OutreachService (duplicate_phone) under the empresa lock.
        static::saving(function (OutreachDraft $draft) {
            $holds = $draft->etapa === 0 && !$draft->indicacao && in_array($draft->status, self::PENDING, true);
            if (!$holds) {
                $draft->primeiro_contato_chave = null;
            } elseif ($draft->primeiro_contato_chave === null) {
                $phone = $draft->lead?->telefone_e164;
                $draft->primeiro_contato_chave = $phone ? self::firstContactKey((int) $draft->empresa_id, $phone) : null;
            }
        });
    }

    public static function firstContactKey(int $empresaId, string $phone): string
    {
        return $empresaId.':'.$phone;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function whatsappChannel(): BelongsTo
    {
        return $this->belongsTo(WhatsAppChannel::class);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(SequenceEnrollment::class, 'sequence_enrollment_id');
    }

    public function isFollowUp(): bool
    {
        return $this->etapa > 0;
    }

    /** @return array{angulo: string, mensagem: string, gancho_usado: ?string}|null */
    public function variante(string $angulo): ?array
    {
        return collect($this->variantes ?? [])->firstWhere('angulo', $angulo);
    }
}
