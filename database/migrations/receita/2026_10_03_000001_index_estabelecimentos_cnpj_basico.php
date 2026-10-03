<?php

use App\Services\Receita\ReceitaSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The CNPJ matcher reaches establishments from a company (name in the razão social, another branch
 * of the same company). New loads get the index from ReceitaSchema; this adds it to the one in use.
 */
return new class extends Migration
{
    protected $connection = 'receita';

    public function up(): void
    {
        DB::connection($this->connection)->statement('CREATE INDEX IF NOT EXISTS estabelecimentos_cnpj_basico_idx ON ' . ReceitaSchema::ATUAL . '.estabelecimentos (cnpj_basico)');
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('DROP INDEX IF EXISTS ' . ReceitaSchema::ATUAL . '.estabelecimentos_cnpj_basico_idx');
    }
};
