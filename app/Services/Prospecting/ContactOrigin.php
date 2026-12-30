<?php

namespace App\Services\Prospecting;

use App\Models\Lead;

/**
 * Where a lead's number was found, in words a message can say ("no site de vocês"). Only the source
 * recorded in lead_contacts: without one there is nothing to say, never a guess. Social networks are
 * never a source (the site scraper doesn't read them).
 */
class ContactOrigin
{
    /** Source of lead_contacts => key of prospecting.number_origin, the most telling first. */
    private const SOURCES = [
        'website_tel'      => 'site',
        'website_wa_link'  => 'site',
        'website_wa_text'  => 'site',
        'linktree'         => 'links',
        'google_places'    => 'google',
        'overture'         => 'internet',
        'cnpj_receita'     => 'cnpj',
        'cnpj_receita_mei' => 'cnpj',
        'web_research'     => 'internet',
    ];

    /** Null for a referred number (that message says who passed it on) or an unrecorded source. */
    public static function phrase(Lead $lead, ?string $phone = null): ?string
    {
        $phone ??= $lead->telefone_e164;
        if ($phone === null || !$lead->exists) {
            return null;
        }

        $origins = $lead->contacts()->where('valor_e164', $phone)->get()
            ->flatMap(fn ($contact) => [$contact->origem, ...(array) $contact->origens])->filter()->all();
        if (in_array('indicacao', $origins, true)) {
            return null;
        }

        foreach (self::SOURCES as $source => $key) {
            if (in_array($source, $origins, true)) {
                return __("prospecting.number_origin.{$key}", [], $lead->empresa?->locale ?: 'pt_BR');
            }
        }

        return null;
    }

    /** For a cold first message: nothing when the number was permitted, which is its own reason. */
    public static function forOpening(Lead $lead): ?string
    {
        $basis = app(ContactPermissionService::class)->prospectingBasis((int) $lead->empresa_id, $lead->telefone_e164);

        return $basis === null || $basis === 'legitimo_interesse' ? self::phrase($lead) : null;
    }
}
