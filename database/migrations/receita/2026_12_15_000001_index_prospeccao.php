<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'receita';

    public function up(): void
    {
        DB::connection($this->connection)->statement('CREATE INDEX IF NOT EXISTS estabelecimentos_prospeccao_idx ON atual.estabelecimentos (uf, municipio, cnae, cnpj)');
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('DROP INDEX IF EXISTS atual.estabelecimentos_prospeccao_idx');
    }
};
