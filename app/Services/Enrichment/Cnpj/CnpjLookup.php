<?php

namespace App\Services\Enrichment\Cnpj;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A company by CNPJ from the first provider that knows it (services.cnpj.providers, in order).
 * The local copy is read every time; the public APIs' answers are cached for 30 days, their
 * failures aren't.
 */
class CnpjLookup
{
    private const PROVIDERS = [
        'receita'      => ReceitaLocalCnpjProvider::class,
        'brasilapi'    => BrasilApiCnpjProvider::class,
        'minhareceita' => MinhaReceitaCnpjProvider::class,
    ];

    private const LOCAL = 'receita';

    /** @return array|null see CnpjProviderInterface::lookup() */
    public function find(string $cnpj): ?array
    {
        // v2: answers now carry uf and municipio.
        $key = "cnpj:v2:{$cnpj}";

        foreach ((array) config('services.cnpj.providers', array_keys(self::PROVIDERS)) as $name) {
            $name = trim($name);
            $class = self::PROVIDERS[$name] ?? null;
            if ($class === null) {
                continue;
            }

            // One cache for every public API: a provider that is down isn't asked again for a cached CNPJ.
            if ($name !== self::LOCAL && Cache::has($key)) {
                return Cache::get($key);
            }

            try {
                /** @var CnpjProviderInterface $provider */
                $provider = app($class);
                $data = $provider->lookup($cnpj);
            } catch (\Throwable $e) {
                Log::info('CNPJ provider failed', ['provider' => $name, 'error' => $e->getMessage()]);
                continue;
            }

            if ($data !== null) {
                if ($name !== self::LOCAL) {
                    Cache::put($key, $data, now()->addDays(30));
                }
                return $data;
            }
        }

        return null;
    }
}
