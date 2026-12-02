<?php

namespace App\Services\Places;

use PDO;

/**
 * The local places copy: one SQLite file, read-only for the app. places:import writes a new file
 * and renames it over this one, so a failed import never touches the data in use.
 */
class PlacesDatabase
{
    /** Metres in one degree of latitude. */
    private const METROS_POR_GRAU = 111_320;

    /** Categories offered to the AI, most common first. */
    private const MAX_CATEGORIAS = 900;

    private ?PDO $pdo = null;

    public function __construct(private readonly ?string $path = null) {}

    public function path(): string
    {
        return $this->path ?? (string) config('places.database');
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    public function meta(string $chave): ?string
    {
        if (!$this->exists()) {
            return null;
        }

        $statement = $this->pdo()->prepare('SELECT valor FROM meta WHERE chave = ?');
        $statement->execute([$chave]);
        $valor = $statement->fetchColumn();

        return $valor === false ? null : (string) $valor;
    }

    /**
     * How many places of each primary category are inside the circle, most common first.
     *
     * @return array<string, int> category => places; empty when the copy has nothing there
     */
    public function categoriesNear(float $lat, float $lng, int $radiusMeters): array
    {
        [$where, $bindings] = $this->circle('p', $lat, $lng, $radiusMeters);

        $statement = $this->pdo()->prepare(
            "SELECT p.categoria, count(*) AS total FROM places p WHERE {$where} AND p.categoria IS NOT NULL "
            . 'GROUP BY p.categoria ORDER BY total DESC, p.categoria LIMIT ' . self::MAX_CATEGORIAS
        );
        $statement->execute($bindings);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Places of one category (primary or alternate), best first: certainty of existing, a mobile
     * phone (likely WhatsApp) and being near.
     *
     * @return list<array<string, mixed>>
     */
    public function byCategory(string $categoria, float $lat, float $lng, int $radiusMeters, int $limit, int $offset = 0): array
    {
        [$where, $bindings] = $this->circle('c', $lat, $lng, $radiusMeters, confidence: false);

        return $this->ranked(
            "FROM place_categories c JOIN places p ON p.id = c.place_id WHERE c.categoria = :categoria AND {$where} AND p.confidence >= :confidence",
            $bindings + ['categoria' => $categoria, 'confidence' => (float) config('places.min_confidence', 0.4)],
            $lat, $lng, $radiusMeters, $limit, $offset,
        );
    }

    /**
     * Places with a word of their name starting with one of $termos (already normalized: NomeNormalizer).
     *
     * @param  non-empty-list<string>  $termos
     * @return list<array<string, mixed>>
     */
    public function byName(array $termos, float $lat, float $lng, int $radiusMeters, int $limit, int $offset = 0): array
    {
        [$where, $bindings] = $this->circle('p', $lat, $lng, $radiusMeters);
        $likes = [];
        foreach (array_values($termos) as $i => $termo) {
            $likes[] = "(' ' || p.nome_busca) LIKE :termo{$i}";
            $bindings["termo{$i}"] = '% ' . str_replace(['%', '_'], '', $termo) . '%';
        }

        return $this->ranked(
            "FROM places p WHERE {$where} AND (" . implode(' OR ', $likes) . ')',
            $bindings,
            $lat, $lng, $radiusMeters, $limit, $offset,
        );
    }

    /** @return list<array<string, mixed>> */
    private function ranked(string $from, array $bindings, float $lat, float $lng, int $radiusMeters, int $limit, int $offset): array
    {
        $distance = $this->distanceSquared('p', $lat, $lng);
        $raio = self::number((float) $radiusMeters ** 2);

        $statement = $this->pdo()->prepare(
            "SELECT p.* {$from} ORDER BY (p.telefone IS NULL), "
            . "p.confidence + 0.15 * p.celular - 0.3 * {$distance} / {$raio} DESC, p.id "
            . 'LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $statement->execute($bindings);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Conditions for being inside the circle: the box uses the index, the distance drops its corners.
     *
     * @return array{string, array<string, float>}
     */
    private function circle(string $alias, float $lat, float $lng, int $radiusMeters, bool $confidence = true): array
    {
        $latDelta = $radiusMeters / self::METROS_POR_GRAU;
        $lngDelta = $radiusMeters / (self::METROS_POR_GRAU * max(0.2, cos(deg2rad($lat))));

        // PDO binds every value as text: columns convert it back, expressions don't, so the
        // distance limit is written into the SQL.
        $where = "{$alias}.lat BETWEEN :lat_min AND :lat_max AND {$alias}.lng BETWEEN :lng_min AND :lng_max AND "
            . $this->distanceSquared($alias, $lat, $lng) . ' <= ' . self::number((float) $radiusMeters ** 2);
        $bindings = [
            'lat_min' => $lat - $latDelta, 'lat_max' => $lat + $latDelta,
            'lng_min' => $lng - $lngDelta, 'lng_max' => $lng + $lngDelta,
        ];

        if ($confidence) {
            $where .= " AND {$alias}.confidence >= :confidence";
            $bindings['confidence'] = (float) config('places.min_confidence', 0.4);
        }

        return [$where, $bindings];
    }

    /** Squared distance in metres² (flat approximation, fine at city scale; SQLite may lack math functions). */
    private function distanceSquared(string $alias, float $lat, float $lng): string
    {
        $dy = "(({$alias}.lat - " . self::number($lat) . ') * ' . self::METROS_POR_GRAU . ')';
        $dx = "(({$alias}.lng - " . self::number($lng) . ') * ' . self::number(self::METROS_POR_GRAU * cos(deg2rad($lat))) . ')';

        return "({$dy} * {$dy} + {$dx} * {$dx})";
    }

    /** A float as a SQL literal: always with a dot, whatever the locale. */
    private static function number(float $value): string
    {
        return '(' . number_format($value, 8, '.', '') . ')';
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO('sqlite:' . $this->path(), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->pdo->exec('PRAGMA query_only = ON');
        }

        return $this->pdo;
    }
}
