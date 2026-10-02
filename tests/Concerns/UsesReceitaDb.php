<?php

namespace Tests\Concerns;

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
        DB::connection('receita')->disconnect();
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
