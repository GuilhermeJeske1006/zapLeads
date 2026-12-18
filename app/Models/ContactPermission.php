<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactPermission extends Model
{
    /** Cold approach by a commercial number. */
    public const PURPOSE_PROSPECTING = 'prospecting';
    /** Campaigns and promotional follow-ups. */
    public const PURPOSE_MARKETING = 'marketing';
    /** Answering what the contact asked. */
    public const PURPOSE_SUPPORT = 'support';
    /** Messages a customer's contract needs (onboarding, billing notices). */
    public const PURPOSE_OPERATIONAL = 'operational';

    public const PURPOSES = [self::PURPOSE_PROSPECTING, self::PURPOSE_MARKETING, self::PURPOSE_SUPPORT, self::PURPOSE_OPERATIONAL];

    /** A commercial opt-out ends these; support and contract messages go on. */
    public const COMMERCIAL_PURPOSES = [self::PURPOSE_PROSPECTING, self::PURPOSE_MARKETING];

    public const BASES = ['consentimento', 'legitimo_interesse', 'execucao_contrato'];

    /** Recorded by a person in the dossier. */
    public const MANUAL_SOURCES = ['form', 'written_request', 'recorded_permission', 'ctwa', 'formulario_externo', 'importacao_com_evidencia'];

    /** Every source; landing comes from the opt-in page, conversa_iniciada from an inbound message. */
    public const SOURCES = [...self::MANUAL_SOURCES, 'landing', 'conversa_iniciada'];

    /** A revocation with nothing to revoke (an opt-out of a number approached on legitimate interest). */
    public const SOURCE_OPT_OUT = 'opt_out';

    /** A form must keep the text accepted and its version. */
    public const SOURCES_WITH_TEXT = ['landing', 'formulario_externo'];

    /** A contact who wrote first allows only being answered, never a commercial approach. */
    public const SOURCE_LIMITS = ['conversa_iniciada' => [self::PURPOSE_SUPPORT]];

    protected $fillable = [
        'empresa_id', 'telefone_e164', 'lead_contact_id', 'purpose', 'base_legal', 'source', 'evidence',
        'texto_aceito', 'versao_texto', 'recorded_by', 'granted_at', 'expires_at', 'revoked_at',
    ];

    protected $casts = ['granted_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->granted_at?->lte(now()) && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function leadContact(): BelongsTo
    {
        return $this->belongsTo(LeadContact::class);
    }
}
