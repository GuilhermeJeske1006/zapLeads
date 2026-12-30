<?php

namespace App\Services\Receita;

use App\Support\NomeNormalizer;
use Closure;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Loads one month of the CNPJ open data, only active establishments of the chosen states plus
 * their companies, partners and Simples/MEI status. Everything goes into a new schema that replaces
 * "atual" only at the end: a load that fails midway leaves the data in use as it was.
 */
class ReceitaImporter
{
    public const UFS = [
        'AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA',
        'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO',
    ];

    private const BATCH = 2000;

    private const PROGRESS_EVERY = 100_000;

    /** @var array<string, array{lidas: int, aceitas: int}> */
    private array $resumo = [];

    /** @var (Closure(string $etapa, array $info): void)|null */
    private ?Closure $progress = null;

    public function __construct(
        private readonly ReceitaSchema $schema,
        private readonly ReceitaDownloader $downloader,
    ) {}

    /** The load "atual" holds: the last one that finished. */
    public function current(): ?object
    {
        return $this->db()->table('receita_imports')->where('status', 'done')->orderByDesc('id')->first();
    }

    /** True when "atual" already holds $mes for exactly these states. */
    public function isCurrent(string $mes, array $ufs): bool
    {
        $current = $this->current();

        return $current !== null && $current->mes === $mes && $current->ufs === implode(',', self::ufs($ufs));
    }

    /**
     * @param  list<string>  $ufs
     * @param  bool  $download  false: only zips already on disk (they are then never deleted)
     * @param  (Closure(string $etapa, array $info): void)|null  $progress  etapas: download, leitura, indices, troca
     * @return array{mes: string, ufs: list<string>, arquivos: array<string, array{lidas: int, aceitas: int}>, segundos: int}
     */
    public function import(string $mes, array $ufs, bool $download = true, ?Closure $progress = null): array
    {
        $target = ReceitaSchema::forMonth($mes);
        $ufs = self::ufs($ufs);
        $this->resumo = [];
        $this->progress = $progress;
        $started = microtime(true);
        self::raiseMemoryLimit();

        $importId = $this->db()->table('receita_imports')->insertGetId([
            'mes' => $mes, 'schema' => $target, 'ufs' => implode(',', $ufs), 'status' => 'running', 'started_at' => now(),
        ]);

        try {
            $this->schema->drop($target);    // left over by a run that died
            $this->schema->create($target);

            // Many small inserts: don't wait for each commit to reach the disk. The swap commits normally.
            $this->db()->statement('SET synchronous_commit TO OFF');

            $municipios = $this->municipios($mes, $download);
            $this->qualificacoes($target, $mes, $download);
            $basicos = $this->estabelecimentos($target, $mes, $download, $ufs, $municipios);
            unset($municipios);
            $this->empresas($target, $mes, $download, $basicos);
            $this->socios($target, $mes, $download, $basicos);
            $this->simples($target, $mes, $download, $basicos);

            $this->db()->statement('SET synchronous_commit TO ON');
            $this->report('indices', ['schema' => $target]);
            $this->schema->createIndexes($target);
            $this->report('troca', ['schema' => $target]);
            $this->schema->swap($target);
        } catch (\Throwable $e) {
            try {
                $this->db()->statement('SET synchronous_commit TO ON');
                $this->schema->drop($target);
            } catch (\Throwable) {
                // The original error is the one worth reporting; the next run drops the leftover schema.
            }
            $this->finish($importId, 'failed', $e->getMessage());
            throw $e;
        }

        $this->finish($importId, 'done');

        return ['mes' => $mes, 'ufs' => $ufs, 'arquivos' => $this->resumo, 'segundos' => (int) round(microtime(true) - $started)];
    }

    /** @return array<string, string> Receita municipality code => normalized name */
    private function municipios(string $mes, bool $download): array
    {
        $map = [];
        $this->read($mes, 'Municipios.zip', $download, function (array $r) use (&$map) {
            $map[$r[0]] = NomeNormalizer::lugar($r[1] ?? '');
            return true;
        });

        return $map;
    }

    private function qualificacoes(string $target, string $mes, bool $download): void
    {
        $this->load($target, 'qualificacoes', $mes, 'Qualificacoes.zip', $download, fn (array $r) => [
            'codigo'    => (int) $r[0],
            'descricao' => self::text($r[1] ?? '') ?? '',
        ]);
    }

    /**
     * Active (situação 02) establishments of $ufs.
     *
     * @return array<int, true> the cnpj_basico of every establishment kept, as int keys
     */
    private function estabelecimentos(string $target, string $mes, bool $download, array $ufs, array $municipios): array
    {
        $ufs = array_fill_keys($ufs, true);
        $basicos = [];

        foreach ($this->parts('Estabelecimentos') as $file) {
            $this->load($target, 'estabelecimentos', $mes, $file, $download, function (array $r) use ($ufs, $municipios, &$basicos) {
                if (count($r) < 28 || (int) $r[5] !== 2 || !isset($ufs[$r[19]])) {
                    return null;
                }
                $basicos[(int) $r[0]] = true;

                return [
                    'cnpj'          => $r[0] . $r[1] . $r[2],
                    'cnpj_basico'   => $r[0],
                    'nome_fantasia' => RegistryName::clean(self::text($r[4])),
                    'nome_busca'    => NomeNormalizer::nome($r[4]),
                    'cnae'          => self::text($r[11]),
                    'data_inicio'   => self::date($r[10]),
                    'logradouro'    => self::text("{$r[13]} {$r[14]}"),
                    'numero'        => self::text($r[15]),
                    'bairro'        => self::text($r[17]),
                    'cep'           => self::text(preg_replace('/\D/', '', $r[18])),
                    'uf'            => $r[19],
                    'municipio'     => $municipios[$r[20]] ?? '',
                    'telefone1'     => self::phone($r[21], $r[22]),
                    'telefone2'     => self::phone($r[23], $r[24]),
                    'email'         => self::text(mb_strtolower($r[27])),
                ];
            });
        }

        return $basicos;
    }

    private function empresas(string $target, string $mes, bool $download, array $basicos): void
    {
        foreach ($this->parts('Empresas') as $file) {
            $this->load($target, 'empresas', $mes, $file, $download, fn (array $r) => isset($basicos[(int) $r[0]]) && count($r) >= 6 ? [
                'cnpj_basico'       => $r[0],
                'razao_social'      => RegistryName::clean(self::text($r[1])),
                'razao_busca'       => NomeNormalizer::nome($r[1]),
                'natureza_juridica' => self::text($r[2]),
                'porte'             => self::text($r[5]),
                'capital_social'    => self::decimal($r[4]),
            ] : null);
        }
    }

    /** Partners without the CPF/CNPJ column (index 3): it is never read. */
    private function socios(string $target, string $mes, bool $download, array $basicos): void
    {
        foreach ($this->parts('Socios') as $file) {
            $this->load($target, 'socios', $mes, $file, $download, fn (array $r) => isset($basicos[(int) $r[0]]) && count($r) >= 11 && trim($r[2]) !== '' ? [
                'cnpj_basico'   => $r[0],
                'identificador' => self::int($r[1]),
                'nome'          => self::text($r[2]),
                'qualificacao'  => self::int($r[4]),
                'faixa_etaria'  => self::int($r[10]),
                'data_entrada'  => self::date($r[5]),
            ] : null);
        }
    }

    private function simples(string $target, string $mes, bool $download, array $basicos): void
    {
        $this->load($target, 'simples', $mes, 'Simples.zip', $download, fn (array $r) => isset($basicos[(int) $r[0]]) && count($r) >= 5 ? [
            'cnpj_basico' => $r[0],
            'opcao_mei'   => $r[4] === 'S',
        ] : null);
    }

    /**
     * Inserts the rows $map keeps (it returns null to skip one), in batches.
     *
     * @param  Closure(list<string>): ?array  $map
     */
    private function load(string $target, string $table, string $mes, string $file, bool $download, Closure $map): void
    {
        $batch = [];
        $insert = function () use (&$batch, $target, $table) {
            if ($batch) {
                $this->db()->table("{$target}.{$table}")->insert($batch);
                $batch = [];
            }
        };

        $this->read($mes, $file, $download, function (array $r) use ($map, &$batch, $insert) {
            $row = $map($r);
            if ($row === null) {
                return false;
            }
            $batch[] = $row;
            if (count($batch) >= self::BATCH) {
                $insert();
            }
            return true;
        });

        $insert();
    }

    /**
     * Runs $each on every row of the file; it returns whether the row was kept.
     *
     * @param  Closure(list<string>): bool  $each
     */
    private function read(string $mes, string $file, bool $download, Closure $each): void
    {
        $path = $this->zip($mes, $file, $download);
        $lidas = $aceitas = 0;

        foreach (ReceitaCsv::rows($path) as $row) {
            $lidas++;
            if ($each($row)) {
                $aceitas++;
            }
            if ($lidas % self::PROGRESS_EVERY === 0) {
                $this->report('leitura', ['arquivo' => $file, 'lidas' => $lidas, 'aceitas' => $aceitas, 'fim' => false]);
            }
        }

        $this->resumo[$file] = ['lidas' => $lidas, 'aceitas' => $aceitas];
        $this->report('leitura', ['arquivo' => $file, 'lidas' => $lidas, 'aceitas' => $aceitas, 'fim' => true]);

        // ≈ 7 GB a month: a zip we downloaded goes as soon as it has been read.
        if ($download && !config('services.receita.keep_zips')) {
            @unlink($path);
        }
    }

    private function zip(string $mes, string $file, bool $download): string
    {
        if ($download) {
            return $this->downloader->fetch($mes, $file, fn (int $bytes, int $total) => $this->report('download', ['arquivo' => $file, 'bytes' => $bytes, 'total' => $total]));
        }

        $path = $this->downloader->path($mes, $file);
        if (!is_file($path)) {
            throw new ReceitaDownloadException("{$file} is not in " . dirname($path) . ' (--sem-download)');
        }

        return $path;
    }

    /** @return list<string> Estabelecimentos0.zip, Estabelecimentos1.zip, ... */
    private function parts(string $prefix): array
    {
        return array_map(fn (int $i) => "{$prefix}{$i}.zip", range(0, max(1, (int) config('services.receita.partes', 10)) - 1));
    }

    private function finish(int $importId, string $status, ?string $erro = null): void
    {
        $this->db()->table('receita_imports')->where('id', $importId)->update([
            'status'      => $status,
            'resumo'      => json_encode($this->resumo),
            'erro'        => $erro !== null ? mb_substr($erro, 0, 2000) : null,
            'finished_at' => now(),
        ]);
    }

    private function report(string $etapa, array $info): void
    {
        $this->progress?->__invoke($etapa, $info);
    }

    private function db(): Connection
    {
        return $this->schema->db();
    }

    /**
     * Valid, uppercase, sorted and unique.
     *
     * @return list<string>
     */
    public static function ufs(array $ufs): array
    {
        $ufs = array_values(array_unique(array_map(fn ($uf) => strtoupper(trim((string) $uf)), $ufs)));
        sort($ufs);

        $invalid = array_diff($ufs, self::UFS);
        if ($ufs === [] || $invalid) {
            throw new InvalidArgumentException('Invalid UF: ' . ($invalid ? implode(', ', $invalid) : 'none given'));
        }

        return $ufs;
    }

    /** Only up: a worker already allowed more (or no limit) keeps it. */
    private static function raiseMemoryLimit(): void
    {
        $toBytes = function (string $value): int {
            $value = trim($value);
            $number = (int) $value;

            return match (strtoupper(substr($value, -1))) {
                'G' => $number * 1024 ** 3,
                'M' => $number * 1024 ** 2,
                'K' => $number * 1024,
                default => $number,
            };
        };

        $current = (string) ini_get('memory_limit');
        $wanted = (string) config('services.receita.memory_limit', '1G');

        if ($current !== '-1' && $toBytes($wanted) > $toBytes($current)) {
            ini_set('memory_limit', $wanted);
        }
    }

    /** Trimmed, without the NUL bytes some rows carry (Postgres refuses them); null when empty. */
    private static function text(string $value): ?string
    {
        $value = trim(str_replace("\0", '', $value));

        return $value === '' ? null : $value;
    }

    private static function int(string $value): ?int
    {
        $value = trim($value);

        return ctype_digit($value) ? (int) $value : null;
    }

    /** "1000,50" → "1000.50" */
    private static function decimal(string $value): ?string
    {
        $value = str_replace(',', '.', trim($value));

        return is_numeric($value) ? $value : null;
    }

    /** "20170210" → "2017-02-10"; "00000000", blank or impossible dates → null. */
    private static function date(string $value): ?string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', trim($value), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** DDD + number, digits only ("47" + "33851125" → "4733851125"); null without a number. */
    private static function phone(string $ddd, string $number): ?string
    {
        $number = preg_replace('/\D/', '', $number);
        if ($number === '' || (int) $number === 0) {
            return null;
        }

        return substr(ltrim(preg_replace('/\D/', '', $ddd), '0') . $number, 0, 15);
    }
}
