<?php

namespace App\Services\Enrichment;

use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuzapiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Which numbers have WhatsApp, and whether as a business (profile name), asked through the
 * empresa's linked WhatsApp in batches of 50. Answers are kept for a while
 * (enrichment.verificacao_dias). Without a linked number, or while WhatsApp asks us to slow
 * down (429), numbers are left unchecked: scoring then relies on the other evidence.
 */
class WhatsAppNumberChecker
{
    private const BATCH = 50;
    private const PAUSED = 'whatsapp:check:paused';

    public function __construct(
        private readonly WhatsAppProvider $provider,
    ) {}

    /**
     * @param  list<string>  $phones  E.164
     * @return array<string, array{tem: bool, business_name: ?string}> by E.164; unchecked numbers are left out
     */
    public function check(Empresa $empresa, array $phones): array
    {
        $results = [];
        $pending = [];
        foreach (array_unique(array_filter($phones)) as $e164) {
            ($cached = Cache::get(self::key($e164))) !== null ? $results[$e164] = $cached : $pending[] = $e164;
        }

        if ($pending === []) {
            return $results;
        }
        if (Cache::has(self::PAUSED)) {
            Log::info('WhatsApp number check paused (rate limited)', ['empresa_id' => $empresa->id, 'numbers' => count($pending)]);
            return $results;
        }

        // Only a linked device answers this: the Cloud API has no lookup, and its token must not
        // reach the WuzAPI server.
        $channel = $empresa->whatsappChannels()->automatable()->sendable()
            ->where('provider', WhatsAppChannel::PROVIDER_WUZAPI)
            ->where('status', 'ready')
            ->orderByDesc('is_default')->orderBy('id')
            ->first();
        if ($channel === null) {
            Log::info('WhatsApp numbers not checked: the empresa has no linked WhatsApp', ['empresa_id' => $empresa->id]);
            return $results;
        }

        foreach (array_chunk($pending, self::BATCH) as $batch) {
            try {
                $answers = $this->provider->checkNumbers($channel, $batch);
            } catch (WuzapiException $e) {
                if ($e->status === 429) {
                    Cache::put(self::PAUSED, true, now()->addSeconds(max(1, $e->retryAfter ?? 60)));
                }
                Log::warning('WhatsApp number check failed', ['empresa_id' => $empresa->id, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
                break;
            }

            foreach ($answers as $answer) {
                $result = ['tem' => $answer['onWhatsApp'], 'business_name' => $answer['businessName'] ?? null];
                $results[$answer['phone']] = $result;
                Cache::put(self::key($answer['phone']), $result, now()->addDays((int) config('enrichment.verificacao_dias', 30)));
            }
        }

        return $results;
    }

    private static function key(string $e164): string
    {
        return "whatsapp:check:{$e164}";
    }
}
