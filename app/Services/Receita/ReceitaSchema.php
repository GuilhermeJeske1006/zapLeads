<?php

namespace App\Services\Receita;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tables of the local CNPJ copy. Each monthly load goes into a schema of its own and only replaces
 * "atual" at the end, so a load that fails midway never touches the data in use. The migration and
 * receita:import build the tables from here.
 */
class ReceitaSchema
{
    /** The data the app reads: always query "atual.<table>". */
    public const ATUAL = 'atual';

    /** The load before the current one, kept until the next swap. */
    public const ANTERIOR = 'anterior';

    private const TABLES = [
        'estabelecimentos' => '
            cnpj varchar(14) NOT NULL,
            cnpj_basico varchar(8) NOT NULL,
            nome_fantasia text,
            nome_busca text NOT NULL DEFAULT \'\',
            cnae varchar(7),
            data_inicio date,
            logradouro text,
            numero text,
            bairro text,
            cep varchar(8),
            uf varchar(2) NOT NULL,
            municipio text NOT NULL,
            telefone1 varchar(15),
            telefone2 varchar(15),
            email text',
        'empresas' => '
            cnpj_basico varchar(8) NOT NULL,
            razao_social text,
            razao_busca text NOT NULL DEFAULT \'\',
            natureza_juridica varchar(4),
            porte varchar(2),
            capital_social numeric',
        // No CPF: the registry masks it, and we have no use for it.
        'socios' => '
            cnpj_basico varchar(8) NOT NULL,
            identificador smallint,
            nome text NOT NULL,
            qualificacao smallint,
            faixa_etaria smallint,
            data_entrada date',
        'simples' => '
            cnpj_basico varchar(8) NOT NULL,
            opcao_mei boolean NOT NULL DEFAULT false',
        'qualificacoes' => '
            codigo smallint NOT NULL,
            descricao text NOT NULL',
    ];

    /** Built after the load: inserting into indexed tables is several times slower. */
    private const INDEXES = [
        'ALTER TABLE %1$s.estabelecimentos ADD PRIMARY KEY (cnpj)',
        'CREATE INDEX estabelecimentos_uf_municipio_idx ON %1$s.estabelecimentos (uf, municipio)',
        'CREATE INDEX estabelecimentos_prospeccao_idx ON %1$s.estabelecimentos (uf, municipio, cnae, cnpj)',
        'CREATE INDEX estabelecimentos_telefone1_idx ON %1$s.estabelecimentos (telefone1)',
        'CREATE INDEX estabelecimentos_telefone2_idx ON %1$s.estabelecimentos (telefone2)',
        'CREATE INDEX estabelecimentos_cep_idx ON %1$s.estabelecimentos (cep)',
        'CREATE INDEX estabelecimentos_cnpj_basico_idx ON %1$s.estabelecimentos (cnpj_basico)',
        'CREATE INDEX estabelecimentos_nome_busca_trgm ON %1$s.estabelecimentos USING gin (nome_busca public.gin_trgm_ops)',
        'ALTER TABLE %1$s.empresas ADD PRIMARY KEY (cnpj_basico)',
        'CREATE INDEX empresas_razao_busca_trgm ON %1$s.empresas USING gin (razao_busca public.gin_trgm_ops)',
        'CREATE INDEX socios_cnpj_basico_idx ON %1$s.socios (cnpj_basico)',
        'CREATE INDEX socios_nome_idx ON %1$s.socios (nome)',
        'ALTER TABLE %1$s.simples ADD PRIMARY KEY (cnpj_basico)',
        'ALTER TABLE %1$s.qualificacoes ADD PRIMARY KEY (codigo)',
    ];

    public function __construct(private readonly string $connection = 'receita') {}

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(self::TABLES);
    }

    public function db(): Connection
    {
        return DB::connection($this->connection);
    }

    /** The schema and its empty tables, without indexes. */
    public function create(string $schema): void
    {
        $schema = self::quoted($schema);

        $this->db()->statement("CREATE SCHEMA {$schema}");
        foreach (self::TABLES as $table => $columns) {
            $this->db()->statement("CREATE TABLE {$schema}.{$table} ({$columns})");
        }
    }

    public function createIndexes(string $schema): void
    {
        $quoted = self::quoted($schema);

        foreach (self::INDEXES as $sql) {
            $this->db()->statement(sprintf($sql, $quoted));
        }
        foreach (array_keys(self::TABLES) as $table) {
            $this->db()->statement("ANALYZE {$quoted}.{$table}");
        }
    }

    /** $schema becomes "atual" and the current one "anterior", in one transaction. */
    public function swap(string $schema): void
    {
        $quoted = self::quoted($schema);

        $this->db()->transaction(function () use ($quoted) {
            $this->db()->statement('DROP SCHEMA IF EXISTS ' . self::ANTERIOR . ' CASCADE');
            if ($this->exists(self::ATUAL)) {
                $this->db()->statement('ALTER SCHEMA ' . self::ATUAL . ' RENAME TO ' . self::ANTERIOR);
            }
            $this->db()->statement("ALTER SCHEMA {$quoted} RENAME TO " . self::ATUAL);
        });
    }

    public function drop(string $schema): void
    {
        $this->db()->statement('DROP SCHEMA IF EXISTS ' . self::quoted($schema) . ' CASCADE');
    }

    public function exists(string $schema): bool
    {
        return $this->db()->table('information_schema.schemata')->where('schema_name', $schema)->exists();
    }

    /** "receita_2026_09" for the load of 2026-09. */
    public static function forMonth(string $mes): string
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
            throw new InvalidArgumentException("Invalid month: {$mes} (use YYYY-MM)");
        }

        return 'receita_' . str_replace('-', '_', $mes);
    }

    /** Schema names come from our code only; still never interpolated unchecked. */
    private static function quoted(string $schema): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $schema)) {
            throw new InvalidArgumentException("Invalid schema name: {$schema}");
        }

        return '"' . $schema . '"';
    }
}
