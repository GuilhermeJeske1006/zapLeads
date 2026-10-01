<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Where a number's residential proxy exits: the empresa's city when wuapi has it, otherwise a
 * city of its country (the country is what WhatsApp looks at most; it must be exact).
 */
class ProxyLocationResolver
{
    public function __construct(
        private readonly WhatsAppProvider $provider,
    ) {}

    /**
     * @return array{country: string, city: string}
     * @throws WuapiException when wuapi has no location in the country
     */
    public function for(Empresa $empresa): array
    {
        $country = strtoupper((string) ($empresa->country ?: config('services.wuapi.proxy_country', 'BR')));
        // "Joinville - SC", "Joinville/SC", "Joinville, SC"
        $city = trim((string) preg_split('/\s*[-\/,]\s*/', trim((string) $empresa->cidade))[0]);

        return Cache::remember('wuapi-proxy:' . $country . ':' . Str::slug($city), now()->addDay(), function () use ($country, $city) {
            $location = ($city !== '' ? $this->cityMatch($this->provider->proxyLocations($city, $country), $city) : null)
                ?? ($this->provider->proxyLocations(null, $country)[0] ?? null);

            if ($location === null) {
                throw new WuapiException("wuapi has no proxy location in {$country}", 'unsupported_proxy_location');
            }

            return ['country' => (string) $location['country'], 'city' => (string) $location['city']];
        });
    }

    /**
     * The search also matches prefixes and country names: only a city whose name is the one asked
     * (accents and case aside) counts.
     *
     * @param list<array<string, mixed>> $items
     */
    private function cityMatch(array $items, string $city): ?array
    {
        $wanted = Str::lower(Str::ascii($city));

        foreach ($items as $item) {
            $names = [Str::lower(Str::ascii((string) ($item['cityName'] ?? ''))), Str::lower(Str::ascii((string) ($item['city'] ?? '')))];
            if (in_array($wanted, $names, true) || in_array(str_replace(' ', '', $wanted), $names, true)) {
                return $item;
            }
        }

        return null;
    }
}
