<?php

/*
 * Lead score weights by variant (LeadScoringService). "v2" is the baseline; "necessidade" gives
 * less weight to proximity and more to confirmed pain/need (spec P3). The variant used is stored
 * in ai_insights.score_variant, so results can be compared per variant. After switching:
 * php artisan leads:score.
 */
return [
    'variant' => env('LEAD_SCORE_VARIANT', 'v2'),

    'variants' => [
        'v2' => ['fit' => 0.40, 'contatabilidade' => 0.25, 'dor' => 0.20, 'proximidade' => 0.15],
        'necessidade' => ['fit' => 0.40, 'contatabilidade' => 0.25, 'dor' => 0.30, 'proximidade' => 0.05],
    ],
];
