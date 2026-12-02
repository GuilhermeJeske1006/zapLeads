<?php

namespace App\Services\Prospecting\Providers;

/**
 * A provider that can't read free text queries: its search terms are categories of the places
 * around the point ("barber_shop") and words of their names, any of them ("nome:marmita|pizzaria").
 */
interface CategorySearchProvider extends PlacesProviderInterface
{
    public const NOME = 'nome:';
    public const OU = '|';

    /** @return array<string, int> category => places around the point; empty when it has no data there */
    public function categoriesNear(float $lat, float $lng, int $radiusMeters): array;
}
