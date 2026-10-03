<?php

namespace Tests\Feature\Receita;

use App\Services\Enrichment\Cnpj\CnpjLookup;
use App\Services\Enrichment\Cnpj\ReceitaLocalCnpjProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class ReceitaLocalCnpjProviderTest extends TestCase
{
    use UsesReceitaDb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReceitaDb();
        $this->receitaImportada();

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();

        parent::tearDown();
    }

    public function test_reads_the_company_from_the_local_copy(): void
    {
        $this->receitaEstabelecimento('22333444000181',
            ['nome_fantasia' => 'STUDIO BELLA', 'telefone1' => '4733221100', 'telefone2' => '47999990000', 'email' => 'contato@bella.com.br'],
            ['razao_social' => 'STUDIO BELLA BELEZA LTDA', 'porte' => '01'],
            [['nome' => 'MARIA DE SOUZA', 'qualificacao' => 49], ['nome' => 'JOAO DE SOUZA', 'qualificacao' => 22, 'data_entrada' => '2018-01-01']],
            mei: false,
        );

        $data = app(ReceitaLocalCnpjProvider::class)->lookup('22333444000181');

        $this->assertSame('STUDIO BELLA BELEZA LTDA', $data['razao_social']);
        $this->assertSame('STUDIO BELLA', $data['nome_fantasia']);
        $this->assertSame(['ME', 'ATIVA', '2015-03-10', '9602-5/01'], [$data['porte'], $data['situacao'], $data['data_abertura'], $data['cnae']]);
        $this->assertSame(['4733221100', '47999990000'], $data['telefones']);
        $this->assertSame(['SC', 'brusque'], [$data['uf'], $data['municipio']]);
        $this->assertSame('2062', $data['natureza_juridica']);
        $this->assertSame([
            ['nome' => 'MARIA DE SOUZA', 'qualificacao_codigo' => 49, 'qualificacao' => 'Sócio-Administrador', 'identificador' => 2, 'faixa_etaria' => 5, 'data_entrada' => '2015-03-10'],
            ['nome' => 'JOAO DE SOUZA', 'qualificacao_codigo' => 22, 'qualificacao' => 'Sócio', 'identificador' => 2, 'faixa_etaria' => 5, 'data_entrada' => '2018-01-01'],
        ], $data['socios']);
    }

    public function test_mei_and_unknown_cnpj(): void
    {
        $this->receitaEstabelecimento('33444555000181', [], ['razao_social' => '33.444.555 ANA PAULA DA SILVA'], mei: true);

        $this->assertSame('MEI', app(ReceitaLocalCnpjProvider::class)->lookup('33444555000181')['porte']);
        $this->assertNull(app(ReceitaLocalCnpjProvider::class)->lookup('44555666000181'));
    }

    public function test_lookup_tries_the_local_copy_first_and_caches_only_the_public_apis(): void
    {
        $this->receitaEstabelecimento('22333444000181', ['nome_fantasia' => 'STUDIO BELLA']);
        Http::fake(['brasilapi.com.br/api/cnpj/v1/44555666000181' => Http::response([
            'razao_social' => 'PADARIA FECHADA LTDA', 'descricao_situacao_cadastral' => 'BAIXADA', 'uf' => 'SC', 'municipio' => 'BRUSQUE',
        ])]);

        $local = app(CnpjLookup::class)->find('22333444000181');
        $remote = app(CnpjLookup::class)->find('44555666000181');

        $this->assertSame('STUDIO BELLA', $local['nome_fantasia']);
        $this->assertSame(['BAIXADA', 'BRUSQUE'], [$remote['situacao'], $remote['municipio']], 'not in the copy (closed): the public API tells');
        Http::assertSentCount(1);
        $this->assertFalse(Cache::has('cnpj:v3:22333444000181'));
        $this->assertTrue(Cache::has('cnpj:v3:44555666000181'));
    }
}
