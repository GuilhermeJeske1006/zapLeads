<?php

namespace Tests\Feature\Receita;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class ReceitaPublishTest extends TestCase
{
    use UsesReceitaDb;

    private const DESTINO = 'receita_publish_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReceitaDb();

        $this->recreateDestination();
        config([
            'database.connections.receita_destino' => [...config('database.connections.receita'), 'database' => self::DESTINO],
            'services.receita.publish_url'         => 'postgresql://destino.test/' . self::DESTINO,
        ]);
        DB::purge('receita_destino');
    }

    protected function tearDown(): void
    {
        if ($this->receitaDbReady) {
            DB::purge('receita_destino');
            DB::connection('receita')->statement('DROP DATABASE IF EXISTS ' . self::DESTINO . ' WITH (FORCE)');
        }
        $this->tearDownReceitaDb();
        parent::tearDown();
    }

    public function test_it_prepares_an_empty_destination_and_copies_the_data_with_its_indexes(): void
    {
        $this->receitaImportada();
        // Characters COPY has to escape, and a NULL beside an empty string.
        $this->receitaEstabelecimento(
            '12345678000195',
            ['nome_fantasia' => "BAR\tDO \\N JOÃO\n2", 'bairro' => '', 'numero' => null],
            socios: [['nome' => 'JOAO DA SILVA']],
            mei: true,
        );

        $this->artisan('receita:publicar')->assertSuccessful();

        $local = (array) DB::connection('receita')->table('atual.estabelecimentos')->first();
        $remoto = (array) DB::connection('receita_destino')->table('atual.estabelecimentos')->first();
        $this->assertSame($local, $remoto);
        $this->assertSame(1, DB::connection('receita_destino')->table('atual.socios')->count());
        $this->assertSame(1, DB::connection('receita_destino')->table('receita_imports')->where('status', 'done')->count());
        $this->assertTrue(DB::connection('receita_destino')->table('pg_indexes')
            ->where('schemaname', 'atual')->where('indexname', 'estabelecimentos_nome_busca_trgm')->exists());
        // The local connection is the local copy again.
        $this->assertNotSame(self::DESTINO, DB::connection('receita')->getDatabaseName());
        $this->assertSame([], glob(storage_path('app/receita/publicar-*')));
    }

    public function test_it_replaces_the_destination_only_when_there_is_something_new(): void
    {
        $this->receitaImportada();
        $this->receitaEstabelecimento('12345678000195');
        $this->artisan('receita:publicar')->assertSuccessful();

        $this->receitaEstabelecimento('98765432000198');
        // Same month and states: nothing is sent.
        $this->artisan('receita:publicar')->assertSuccessful();
        $this->assertSame(1, DB::connection('receita_destino')->table('atual.estabelecimentos')->count());

        $this->artisan('receita:publicar', ['--forcar' => true])->assertSuccessful();
        $this->assertSame(2, DB::connection('receita_destino')->table('atual.estabelecimentos')->count());
        $this->assertSame(1, DB::connection('receita_destino')->table('anterior.estabelecimentos')->count());
    }

    public function test_it_refuses_without_a_destination_or_with_the_local_copy_as_one(): void
    {
        $this->receitaImportada();

        config(['services.receita.publish_url' => null]);
        $this->artisan('receita:publicar')->assertFailed();

        config([
            'services.receita.publish_url'         => 'postgresql://destino.test/x',
            'database.connections.receita_destino' => config('database.connections.receita'),
        ]);
        DB::purge('receita_destino');
        $this->artisan('receita:publicar')->assertFailed();
    }

    private function recreateDestination(): void
    {
        DB::connection('receita')->statement('DROP DATABASE IF EXISTS ' . self::DESTINO . ' WITH (FORCE)');
        DB::connection('receita')->statement('CREATE DATABASE ' . self::DESTINO);
    }
}
