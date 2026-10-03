<?php

namespace Tests\Concerns;

use App\Support\NomeNormalizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Tests on the real Postgres of the "receita" connection (receita_test database). Skipped when it
 * isn't running: docker compose up -d receita-db.
 */
trait UsesReceitaDb
{
    private bool $receitaDbReady = false;

    protected function setUpReceitaDb(): void
    {
        try {
            DB::connection('receita')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Receita Postgres is not running (docker compose up -d receita-db): ' . $e->getMessage());
        }

        $this->receitaDbReady = true;
        $this->dropReceitaSchemas();
        Artisan::call('migrate:fresh', ['--database' => 'receita', '--path' => 'database/migrations/receita', '--force' => true]);
    }

    /** Also runs after a skip: then there is nothing to clean. */
    protected function tearDownReceitaDb(): void
    {
        if (!$this->receitaDbReady) {
            return;
        }

        $this->dropReceitaSchemas();
        DB::connection('receita')->table('receita_imports')->delete();
        DB::connection('receita')->disconnect();
    }

    /**
     * One active establishment in "atual" (plus its company, partners and Simples row), as
     * receita:import would leave it. Defaults: a Brusque/SC company with no trade name.
     */
    protected function receitaEstabelecimento(string $cnpj, array $estabelecimento = [], array $empresa = [], array $socios = [], ?bool $mei = null): void
    {
        $db = DB::connection('receita');
        $basico = substr($cnpj, 0, 8);

        $db->table('atual.estabelecimentos')->insert([
            'cnpj' => $cnpj, 'cnpj_basico' => $basico, 'nome_fantasia' => null, 'cnae' => '9602501', 'data_inicio' => '2015-03-10',
            'logradouro' => 'RUA EXEMPLO', 'numero' => '100', 'bairro' => 'CENTRO', 'cep' => '88350000',
            'uf' => 'SC', 'municipio' => 'brusque', 'telefone1' => null, 'telefone2' => null, 'email' => null,
            ...$estabelecimento,
            'nome_busca' => NomeNormalizer::nome($estabelecimento['nome_fantasia'] ?? null),
        ]);

        if (!$db->table('atual.empresas')->where('cnpj_basico', $basico)->exists()) {
            $razao = $empresa['razao_social'] ?? 'EMPRESA EXEMPLO LTDA';
            $db->table('atual.empresas')->insert([
                'cnpj_basico' => $basico, 'natureza_juridica' => '2062', 'porte' => '01', 'capital_social' => 1000,
                ...$empresa,
                'razao_social' => $razao, 'razao_busca' => NomeNormalizer::nome($razao),
            ]);
        }

        foreach ($socios as $socio) {
            $db->table('atual.socios')->insert(['cnpj_basico' => $basico, 'identificador' => 2, 'qualificacao' => 49, 'faixa_etaria' => 5, 'data_entrada' => '2015-03-10', ...$socio]);
        }

        if ($mei !== null) {
            $db->table('atual.simples')->insert(['cnpj_basico' => $basico, 'opcao_mei' => $mei]);
        }
    }

    /** A finished load for $ufs, so the copy counts as covering them. */
    protected function receitaImportada(array $ufs = ['SC']): void
    {
        $db = DB::connection('receita');
        $db->table('receita_imports')->insert([
            'mes' => '2026-09', 'schema' => 'receita_2026_09', 'ufs' => implode(',', $ufs), 'status' => 'done',
            'started_at' => now(), 'finished_at' => now(),
        ]);
        $db->table('atual.qualificacoes')->insertOrIgnore([
            ['codigo' => 5, 'descricao' => 'Administrador'], ['codigo' => 22, 'descricao' => 'Sócio'],
            ['codigo' => 49, 'descricao' => 'Sócio-Administrador'], ['codigo' => 65, 'descricao' => 'Titular Pessoa Física Residente ou Domiciliado no Brasil'],
        ]);
    }

    private function dropReceitaSchemas(): void
    {
        $db = DB::connection('receita');
        $schemas = $db->table('information_schema.schemata')
            ->where(fn ($q) => $q->whereIn('schema_name', ['atual', 'anterior'])->orWhere('schema_name', 'like', 'receita\_%'))
            ->pluck('schema_name');

        foreach ($schemas as $schema) {
            $db->statement("DROP SCHEMA \"{$schema}\" CASCADE");
        }
    }
}
