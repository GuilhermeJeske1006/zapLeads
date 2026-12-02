<?php

namespace App\Services\Prospecting\Providers;

use App\Services\Places\PlacesDatabase;
use App\Support\NomeNormalizer;

/** Search in the local copy of Overture Maps Places (places:import): no API call, no cost. */
class OvertureProvider implements CategorySearchProvider
{
    private const PAGE = 20;

    /** Shorter words match too much ("bar" starts "barbearia"). */
    private const MIN_NOME = 4;

    public function __construct(
        private readonly PlacesDatabase $database,
    ) {}

    public function name(): string
    {
        return 'overture';
    }

    public function categoriesNear(float $lat, float $lng, int $radiusMeters): array
    {
        return $this->database->categoriesNear($lat, $lng, $radiusMeters);
    }

    /** The page token is the offset of the next page. */
    public function nearbySearch(float $lat, float $lng, int $radiusMeters, string $keyword, ?string $pageToken = null): array
    {
        $offset = max(0, (int) $pageToken);

        if (str_starts_with($keyword, self::NOME)) {
            $termos = array_values(array_filter(
                array_map(fn (string $t) => NomeNormalizer::nome($t), explode(self::OU, substr($keyword, strlen(self::NOME)))),
                fn (string $t) => mb_strlen($t) >= self::MIN_NOME,
            ));
            $rows = $termos !== [] ? $this->database->byName($termos, $lat, $lng, $radiusMeters, self::PAGE, $offset) : [];
        } else {
            $rows = $this->database->byCategory($keyword, $lat, $lng, $radiusMeters, self::PAGE, $offset);
        }

        return [
            'places' => array_map(fn (array $p) => [
                'external_id'        => (string) $p['id'],
                'name'               => (string) $p['nome'],
                'lat'                => (float) $p['lat'],
                'lng'                => (float) $p['lng'],
                'address'            => $p['endereco'],
                'phone'              => $p['telefone'],
                'website'            => $p['website'],
                'rating'             => null,
                'user_ratings_total' => null,
                'types'              => $p['categoria'] !== null ? [$p['categoria']] : null,
            ], $rows),
            'next_page_token' => count($rows) === self::PAGE ? (string) ($offset + self::PAGE) : null,
        ];
    }
}
