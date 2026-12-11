<?php

use App\Services\Receita\ReceitaSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OwnerCompanies finds the other companies of a lead's partners by name. New loads get the index
 * from ReceitaSchema; this adds it to the one in use.
 */
return new class extends Migration
{
    protected $connection = 'receita';

    public function up(): void
    {
        DB::connection($this->connection)->statement('CREATE INDEX IF NOT EXISTS socios_nome_idx ON ' . ReceitaSchema::ATUAL . '.socios (nome)');
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('DROP INDEX IF EXISTS ' . ReceitaSchema::ATUAL . '.socios_nome_idx');
    }
};
