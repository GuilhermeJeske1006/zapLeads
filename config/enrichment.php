<?php

/*
| Lead contacts: how likely each number is to be the owner's WhatsApp (0-100), ContactScorer.
| Starting values; replies record which sources led to the owner: php artisan leads:contact-sources.
*/
return [

    'pontuacao' => [
        // By source; a number several sources found takes the best.
        'base' => [
            'ponte_dono'       => 85,   // wrote to us through the link the front desk forwarded, saying they're responsible
            'indicacao'        => 70,   // given by the company in a conversation
            'manual'           => 70,   // typed by the user
            'cnpj_receita_mei' => 60,   // a MEI's registry phone: the company is the person
            'cnpj_socio_mei'   => 50,   // the registry phone of the owner's own MEI / individual company
            'cnpj_socio'       => 20,   // of another company of a partner: below the business' own listing
            // Same name and city only, maybe a namesake: listed for the user, never picked alone.
            'cnpj_socio_provavel' => -10,
            'website_wa_link'  => 45,
            'website_wa_text'  => 45,
            'linktree'         => 40,
            'cnpj_receita'     => 30,   // often the accountant's
            'website_tel'      => 25,
            'google_places'    => 25,
            'overture'         => 25,   // public listings (Overture Maps), mostly from the business' own page
            'web_research'     => 25,
        ],
        'base_outros'       => 20,
        'celular'           => 15,
        'sem_business_name' => 10,      // checked on WhatsApp and no business profile: a person's number
        'varias_fontes'     => 15,      // found by two sources or more
        'porte_demais'      => -20,     // a big company: its owner isn't on this WhatsApp
    ],

    // From here a number with WhatsApp can be the lead's primary contact; below, not worth messaging.
    'minimo' => (int) env('ENRICHMENT_CONTACT_MIN', 20),

    // From here the message is written to the owner (estrategia "direto"); below, it asks the
    // company for the owner's contact ("pedir_indicacao").
    'direto' => (int) env('ENRICHMENT_CONTACT_DIRECT', 70),

    // How long a WhatsApp check (has WhatsApp, business name) is trusted before asking again.
    'verificacao_dias' => (int) env('ENRICHMENT_WHATSAPP_CHECK_DAYS', 30),

];
