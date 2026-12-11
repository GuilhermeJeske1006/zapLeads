<?php

namespace App\Services\Enrichment;

use App\Services\Costs\UsageMeter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client;

/** Twilio Lookup v2 line type intelligence: paid per query, so cached for 30 days per number. */
class TwilioLineTypeLookup
{
    /** @return 'mobile'|'fixed'|'voip'|'toll_free'|null null when unknown or the lookup failed */
    public function lineType(string $e164): ?string
    {
        $key = "lookup:line_type:{$e164}";
        if (Cache::has($key)) {
            return Cache::get($key);
        }

        try {
            $type = app(UsageMeter::class)->paid((float) config('costs.twilio_lookup.line_type_intelligence'), fn () => $this->fetch($e164));
        } catch (\App\Services\Costs\BudgetExceeded) {
            return null;
        }
        if ($type !== null) {
            Cache::put($key, $type, now()->addDays(30));
        }

        return $type;
    }

    protected function fetch(string $e164): ?string
    {
        try {
            $intelligence = $this->request($e164);
        } catch (\Throwable $e) {
            Log::warning('Twilio Lookup failed', ['phone' => $e164, 'error' => $e->getMessage()]);
            return null;
        }

        // Answered, so billed, even when the type comes back unknown.
        app(UsageMeter::class)->lookup();

        return match ($intelligence['type'] ?? null) {
            'mobile'                    => 'mobile',
            'landline'                  => 'fixed',
            'fixedVoip', 'nonFixedVoip' => 'voip',
            'tollFree'                  => 'toll_free',
            default                     => null,
        };
    }

    /** The paid call: line_type_intelligence of the number, as Twilio returns it. */
    protected function request(string $e164): array
    {
        $result = (new Client(config('twilio.sid'), config('twilio.token')))
            ->lookups->v2->phoneNumbers($e164)
            ->fetch(['fields' => 'line_type_intelligence']);

        return (array) ($result->lineTypeIntelligence ?? []);
    }
}
