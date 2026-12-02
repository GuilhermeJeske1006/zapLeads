<?php

namespace App\Services\Places;

use App\Support\NomeNormalizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Loads Overture Maps Places (https://docs.overturemaps.org/guides/places/) into PlacesDatabase:
 * DuckDB reads the release's parquet files from S3 and writes one JSON per line, keeping the
 * places of the configured country and states that have a phone or a website.
 */
class OvertureImporter
{
    private const CATALOGO = 'https://stac.overturemaps.org/catalog.json';

    /** [xmin, xmax, ymin, ymax]: lets DuckDB skip the files of other regions. */
    private const CAIXAS = ['BR' => [-74.1, -34.7, -33.8, 5.3]];

    private const SCHEMA = [
        'CREATE TABLE places (id TEXT PRIMARY KEY, nome TEXT NOT NULL, nome_busca TEXT NOT NULL, categoria TEXT, '
        . 'lat REAL NOT NULL, lng REAL NOT NULL, confidence REAL NOT NULL, telefone TEXT, celular INTEGER NOT NULL, '
        . 'website TEXT, endereco TEXT)',
        'CREATE TABLE place_categories (categoria TEXT NOT NULL, place_id TEXT NOT NULL, lat REAL NOT NULL, lng REAL NOT NULL)',
        'CREATE TABLE meta (chave TEXT PRIMARY KEY, valor TEXT)',
    ];

    private const INDICES = [
        'CREATE INDEX places_lat_lng ON places (lat, lng)',
        'CREATE INDEX place_categories_busca ON place_categories (categoria, lat, lng)',
    ];

    /** Sites that are a profile, not a website: a lead with only these still has no site. */
    private const REDES = '/(^|\.)(facebook\.com|fb\.com|instagram\.com|wa\.me|whatsapp\.com)$/i';

    public function __construct(private readonly PlacesDatabase $database) {}

    /** The release to import: configured, or the latest one Overture publishes. */
    public function release(): string
    {
        $release = trim((string) config('places.release')) ?: (string) Http::timeout(30)->get(self::CATALOGO)->throw()->json('latest');

        if (!preg_match('/^\d{4}-\d{2}-\d{2}\.\d+$/', $release)) {
            throw new RuntimeException("Unexpected Overture release: '{$release}'");
        }

        return $release;
    }

    /** What the data in use was loaded from, to skip an import that would bring nothing new. */
    public function isCurrent(string $release): bool
    {
        return $this->database->meta('release') === $release && $this->database->meta('area') === $this->area();
    }

    /**
     * Runs DuckDB and loads its output. $arquivo: an export already on disk instead (one JSON per line).
     *
     * @return int places loaded
     */
    public function import(string $release, ?string $arquivo = null): int
    {
        if ($arquivo !== null) {
            return $this->load($arquivo, $release);
        }

        $export = $this->database->path() . '.export.ndjson';
        $this->ensureDirectory();

        try {
            $result = Process::timeout(3600)->input($this->sql($release, $export))->run([(string) config('places.duckdb', 'duckdb'), '-bail']);
            if ($result->failed()) {
                throw new RuntimeException('DuckDB failed: ' . mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 1000));
            }

            return $this->load($export, $release);
        } finally {
            @unlink($export);
        }
    }

    /** The DuckDB script that exports the release to $destino. */
    public function sql(string $release, string $destino): string
    {
        [$pais, $ufs] = $this->scope();

        $where = ["addresses[1].country = '{$pais}'", "coalesce(operating_status, 'open') = 'open'", '(len(phones) > 0 OR len(websites) > 0)'];
        if ($caixa = self::CAIXAS[$pais] ?? null) {
            $where[] = "bbox.xmin BETWEEN {$caixa[0]} AND {$caixa[1]} AND bbox.ymin BETWEEN {$caixa[2]} AND {$caixa[3]}";
        }
        if ($ufs !== []) {
            // Sources write the state both ways.
            $regioes = array_merge(array_map(fn ($uf) => "'{$pais}-{$uf}'", $ufs), array_map(fn ($uf) => "'{$uf}'", $ufs));
            $where[] = 'addresses[1].region IN (' . implode(', ', $regioes) . ')';
        }

        $destino = str_replace("'", "''", $destino);

        return "INSTALL httpfs; LOAD httpfs; SET s3_region = 'us-west-2';\n"
            . 'COPY (SELECT id, names."primary" AS nome, taxonomy."primary" AS categoria, taxonomy.alternates AS alternativas, '
            . '(bbox.ymin + bbox.ymax) / 2 AS lat, (bbox.xmin + bbox.xmax) / 2 AS lng, confidence, phones, websites, '
            . 'addresses[1].freeform AS rua, addresses[1].locality AS cidade, addresses[1].region AS regiao, addresses[1].postcode AS cep '
            . "FROM read_parquet('s3://overturemaps-us-west-2/release/{$release}/theme=places/type=place/*') "
            . 'WHERE ' . implode(' AND ', $where) . ") TO '{$destino}' (FORMAT JSON);\n";
    }

    /** @return int places loaded */
    private function load(string $arquivo, string $release): int
    {
        $entrada = is_file($arquivo) ? fopen($arquivo, 'r') : false;
        if ($entrada === false) {
            throw new RuntimeException("Export not found: {$arquivo}");
        }

        $this->ensureDirectory();
        $novo = $this->database->path() . '.novo';
        @unlink($novo);

        try {
            $pdo = new PDO('sqlite:' . $novo, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            // A file nobody reads until it is renamed: no need to survive a crash halfway.
            $pdo->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF');
            foreach (self::SCHEMA as $sql) {
                $pdo->exec($sql);
            }

            $place = $pdo->prepare('INSERT OR IGNORE INTO places VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $categoria = $pdo->prepare('INSERT INTO place_categories VALUES (?, ?, ?, ?)');
            $total = 0;

            $pdo->beginTransaction();
            while (($linha = fgets($entrada)) !== false) {
                $row = self::row(json_decode($linha, true));
                if ($row === null) {
                    continue;
                }

                [$valores, $categorias] = $row;
                $place->execute($valores);
                if ($place->rowCount() === 0) {
                    continue;
                }
                foreach ($categorias as $nome) {
                    $categoria->execute([$nome, $valores[0], $valores[4], $valores[5]]);
                }
                $total++;
            }

            // An empty export means something changed upstream: keep the data in use.
            if ($total === 0) {
                throw new RuntimeException('The export has no places: the current copy was kept.');
            }

            $meta = $pdo->prepare('INSERT INTO meta VALUES (?, ?)');
            foreach (['release' => $release, 'area' => $this->area(), 'total' => (string) $total, 'importado_em' => now()->toIso8601String()] as $chave => $valor) {
                $meta->execute([$chave, $valor]);
            }
            $pdo->commit();

            foreach (self::INDICES as $sql) {
                $pdo->exec($sql);
            }
            $pdo->exec('ANALYZE');
            unset($place, $categoria, $meta, $pdo);

            rename($novo, $this->database->path());

            return $total;
        } finally {
            fclose($entrada);
            @unlink($novo);
        }
    }

    /**
     * @return array{list<mixed>, list<string>}|null the places row and its categories; null for an unusable line
     */
    private static function row(mixed $p): ?array
    {
        if (!is_array($p) || empty($p['id']) || trim((string) ($p['nome'] ?? '')) === '' || !isset($p['lat'], $p['lng'])) {
            return null;
        }

        $telefones = array_values(array_filter((array) ($p['phones'] ?? []), fn ($t) => is_string($t) && strlen(preg_replace('/\D/', '', $t)) >= 8));
        // A mobile first: it is the one that can have WhatsApp.
        $celulares = array_values(array_filter($telefones, fn (string $t) => preg_match('/^\+55\d{2}9\d{8}$/', $t) === 1));
        $telefone = $celulares[0] ?? $telefones[0] ?? null;

        $website = null;
        foreach ((array) ($p['websites'] ?? []) as $url) {
            $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
            if ($host && !preg_match(self::REDES, $host)) {
                $website = mb_substr($url, 0, 255);
                break;
            }
        }

        $categorias = array_values(array_unique(array_filter([$p['categoria'] ?? null, ...(array) ($p['alternativas'] ?? [])], 'is_string')));
        $nome = mb_substr(trim((string) $p['nome']), 0, 200);

        return [[
            (string) $p['id'],
            $nome,
            NomeNormalizer::nome($nome),
            $p['categoria'] ?? null,
            (float) $p['lat'],
            (float) $p['lng'],
            (float) ($p['confidence'] ?? 0),
            $telefone,
            $celulares !== [] ? 1 : 0,
            $website,
            self::endereco($p),
        ], $categorias];
    }

    /** Written like Google's address ("Rua X, 10, Brusque - SC, 88350-000"), which App\Support\Endereco reads. */
    private static function endereco(array $p): ?string
    {
        $cidade = trim((string) ($p['cidade'] ?? ''));
        $uf = preg_replace('/^[A-Z]{2}-/', '', (string) ($p['regiao'] ?? ''));
        $cep = preg_replace('/\D/', '', (string) ($p['cep'] ?? ''));

        $partes = array_filter([
            trim((string) ($p['rua'] ?? ''), " ,-\t\n"),
            $cidade !== '' && $uf !== '' ? "{$cidade} - {$uf}" : $cidade,
            strlen($cep) === 8 ? substr($cep, 0, 5) . '-' . substr($cep, 5) : null,
        ]);

        return $partes ? mb_substr(implode(', ', $partes), 0, 255) : null;
    }

    private function area(): string
    {
        [$pais, $ufs] = $this->scope();

        return $pais . ($ufs ? ':' . implode(',', $ufs) : '');
    }

    /** @return array{string, list<string>} validated: both go into the DuckDB script */
    private function scope(): array
    {
        $pais = (string) config('places.country', 'BR');
        $ufs = array_values(array_unique((array) config('places.ufs', [])));
        sort($ufs);

        foreach ([$pais, ...$ufs] as $codigo) {
            if (!preg_match('/^[A-Z]{2}$/', (string) $codigo)) {
                throw new InvalidArgumentException("Invalid country or state code: '{$codigo}'");
            }
        }

        return [$pais, $ufs];
    }

    private function ensureDirectory(): void
    {
        $dir = dirname($this->database->path());
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}");
        }
    }
}
