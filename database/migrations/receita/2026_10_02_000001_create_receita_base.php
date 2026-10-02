<?php

use App\Services\Receita\ReceitaSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Runs on the "receita" connection only:
 *   php artisan migrate --database=receita --path=database/migrations/receita
 * Creates an empty "atual" so queries work before the first receita:import.
 */
return new class extends Migration
{
    protected $connection = 'receita';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA public');
        $db->statement('CREATE EXTENSION IF NOT EXISTS unaccent SCHEMA public');

        $schema = new ReceitaSchema($this->connection);
        if (!$schema->exists(ReceitaSchema::ATUAL)) {
            $schema->create(ReceitaSchema::ATUAL);
            $schema->createIndexes(ReceitaSchema::ATUAL);
        }

        Schema::connection($this->connection)->create('receita_imports', function (Blueprint $table) {
            $table->id();
            $table->string('mes', 7);
            $table->string('schema', 63);
            $table->string('ufs');                 // sorted, comma separated
            $table->string('status', 10);          // running | done | failed
            $table->json('resumo')->nullable();    // rows read and accepted per file
            $table->text('erro')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();

            $table->index(['mes', 'ufs', 'status']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('receita_imports');

        $schema = new ReceitaSchema($this->connection);
        $schema->drop(ReceitaSchema::ANTERIOR);
        $schema->drop(ReceitaSchema::ATUAL);
    }
};
