<?php

namespace Tests\Feature\Receita;

use App\Services\Receita\ReceitaImporter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;
use ZipArchive;

class ReceitaImportTest extends TestCase
{
    use UsesReceitaDb;

    private const ACOUGUE = '07396865';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/receita-import-' . uniqid();
        $this->setUpReceitaDb();

        Sleep::fake();
        config(['services.receita.download_path' => $this->dir, 'services.receita.partes' => 1, 'services.receita.keep_zips' => false]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->tearDownReceitaDb();

        parent::tearDown();
    }

    public function test_imports_active_establishments_of_the_chosen_states(): void
    {
        $this->month('2026-09');

        $resumo = $this->importer()->import('2026-09', ['sc'], download: false);

        $db = DB::connection('receita');
        $estab = $db->table('atual.estabelecimentos')->get();
        $this->assertCount(1, $estab, 'only the active establishment in SC');

        $acougue = $estab->first();
        $this->assertSame('07396865000168', $acougue->cnpj);
        $this->assertSame('AÇOUGUE SÃO JOSÉ', $acougue->nome_fantasia);
        $this->assertSame('acougue sao jose', $acougue->nome_busca);
        $this->assertSame('brusque', $acougue->municipio);
        $this->assertSame('RUA TUCANEIRA', $acougue->logradouro);
        $this->assertSame('88350000', $acougue->cep);
        $this->assertSame('4733851125', $acougue->telefone1);
        $this->assertSame('47999998888', $acougue->telefone2);
        $this->assertSame('contato@acougue.com.br', $acougue->email);
        $this->assertSame('2005-05-18', $acougue->data_inicio);

        $empresa = $db->table('atual.empresas')->sole();
        $this->assertSame(self::ACOUGUE, $empresa->cnpj_basico);
        $this->assertSame('JOSÉ DA SILVA AÇOUGUE LTDA', $empresa->razao_social);
        $this->assertSame('jose da silva acougue', $empresa->razao_busca);
        $this->assertSame('01', $empresa->porte);
        $this->assertEquals(1000.5, $empresa->capital_social);

        $socios = $db->table('atual.socios')->orderBy('nome')->get();
        $this->assertSame(['GERSON HOFFMANN', 'MITZI HARTMANN'], $socios->pluck('nome')->all());
        $this->assertSame([49, 22], $socios->pluck('qualificacao')->all());
        $this->assertSame('2005-05-18', $socios->first()->data_entrada);
        $this->assertSame(6, $socios->first()->faixa_etaria);
        $this->assertNotContains('cpf', array_map('strtolower', $db->getSchemaBuilder()->getColumnListing('atual.socios')));
        $this->assertSame(0, $db->table('atual.socios')->where('nome', 'like', '%*%')->count());

        $this->assertTrue((bool) $db->table('atual.simples')->sole()->opcao_mei);
        $this->assertSame('Sócio-Administrador', $db->table('atual.qualificacoes')->where('codigo', 49)->value('descricao'));

        $this->assertSame(['lidas' => 3, 'aceitas' => 1], $resumo['arquivos']['Estabelecimentos0.zip']);
        $this->assertSame(['lidas' => 4, 'aceitas' => 1], $resumo['arquivos']['Empresas0.zip']);

        $import = $db->table('receita_imports')->sole();
        $this->assertSame(['done', '2026-09', 'SC'], [$import->status, $import->mes, $import->ufs]);
        $this->assertSame(1, json_decode($import->resumo, true)['Estabelecimentos0.zip']['aceitas']);
    }

    public function test_a_new_month_replaces_atual_and_the_old_one_becomes_anterior(): void
    {
        $this->month('2026-08', fantasia: 'ACOUGUE DE AGOSTO');
        $this->importer()->import('2026-08', ['SC'], download: false);

        $this->month('2026-09', fantasia: 'ACOUGUE DE SETEMBRO');
        $this->importer()->import('2026-09', ['SC'], download: false);

        $db = DB::connection('receita');
        $this->assertSame('ACOUGUE DE SETEMBRO', $db->table('atual.estabelecimentos')->value('nome_fantasia'));
        $this->assertSame('ACOUGUE DE AGOSTO', $db->table('anterior.estabelecimentos')->value('nome_fantasia'));
        $this->assertFalse($db->table('information_schema.schemata')->where('schema_name', 'like', 'receita\_%')->exists());
        $this->assertSame('2026-09', $this->importer()->current()->mes);
    }

    public function test_a_failure_midway_keeps_atual_as_it_was(): void
    {
        $this->month('2026-08', fantasia: 'ACOUGUE DE AGOSTO');
        $this->importer()->import('2026-08', ['SC'], download: false);

        $this->month('2026-09', fantasia: 'ACOUGUE DE SETEMBRO');
        file_put_contents("{$this->dir}/2026-09/Socios0.zip", 'not a zip');

        try {
            $this->importer()->import('2026-09', ['SC'], download: false);
            $this->fail('A corrupt zip was imported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Socios0.zip', $e->getMessage());
        }

        $db = DB::connection('receita');
        $this->assertSame('ACOUGUE DE AGOSTO', $db->table('atual.estabelecimentos')->value('nome_fantasia'));
        $this->assertFalse($db->table('information_schema.schemata')->where('schema_name', 'receita_2026_09')->exists());

        $failed = $db->table('receita_imports')->orderByDesc('id')->first();
        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('Socios0.zip', $failed->erro);
        $this->assertSame('2026-08', $this->importer()->current()->mes);
    }

    public function test_downloaded_zips_are_deleted_once_read(): void
    {
        $this->month('2026-09');
        $zips = collect(File::files("{$this->dir}/2026-09"))->mapWithKeys(fn ($file) => [$file->getFilename() => file_get_contents($file->getPathname())]);
        File::deleteDirectory("{$this->dir}/2026-09");

        Http::preventStrayRequests();
        Http::fake(['receita.test/2026-09/*' => function (Request $request) use ($zips) {
            $body = $zips[basename($request->url())] ?? null;
            if ($body === null) {
                return Http::response('', 404);
            }

            return $request->method() === 'HEAD' ? Http::response('', 200, ['Content-Length' => (string) strlen($body)]) : Http::response($body);
        }]);

        $this->importer()->import('2026-09', ['SC']);

        $this->assertSame(1, DB::connection('receita')->table('atual.estabelecimentos')->count());
        $this->assertSame([], File::files("{$this->dir}/2026-09"));
    }

    public function test_the_command_skips_a_month_already_imported_unless_forced(): void
    {
        $this->month('2026-09');
        $args = ['--mes' => '2026-09', '--uf' => ['SC'], '--sem-download' => true];

        $this->artisan('receita:import', $args)->assertSuccessful();
        $this->artisan('receita:import', $args)->expectsOutputToContain('already holds 2026-09')->assertSuccessful();
        $this->assertSame(1, DB::connection('receita')->table('receita_imports')->count());

        $this->artisan('receita:import', [...$args, '--forcar' => true])->assertSuccessful();
        $this->assertSame(2, DB::connection('receita')->table('receita_imports')->where('status', 'done')->count());
        $this->assertFileExists("{$this->dir}/2026-09/Estabelecimentos0.zip", 'zips given with --sem-download are kept');
    }

    public function test_the_command_rejects_unknown_states_and_months(): void
    {
        $this->artisan('receita:import', ['--uf' => ['XX'], '--mes' => '2026-09', '--sem-download' => true])
            ->expectsOutputToContain('Invalid UF: XX')
            ->assertFailed();

        $this->artisan('receita:import', ['--uf' => ['SC'], '--mes' => '2026-13', '--sem-download' => true])
            ->expectsOutputToContain('Invalid month')
            ->assertFailed();

        $this->artisan('receita:import', ['--uf' => ['SC'], '--sem-download' => true])
            ->expectsOutputToContain('Pass --mes')
            ->assertFailed();
    }

    private function importer(): ReceitaImporter
    {
        return app(ReceitaImporter::class);
    }

    /**
     * The zips of one month: an active establishment in SC, one closed down in SC and an active
     * one in PR, plus their companies, partners and Simples, written in Latin-1 like the real files.
     */
    private function month(string $mes, string $fantasia = 'AÇOUGUE SÃO JOSÉ'): void
    {
        $this->zip($mes, 'Municipios.zip', [['8297', 'BRUSQUE'], ['7535', 'CURITIBA']]);
        $this->zip($mes, 'Qualificacoes.zip', [['49', 'Sócio-Administrador'], ['22', 'Sócio']]);

        $this->zip($mes, 'Estabelecimentos0.zip', [
            $this->estabelecimento(self::ACOUGUE, '0001', '68', $fantasia, '02', 'SC', '8297', ['47', '33851125', '47', '999998888'], 'CONTATO@ACOUGUE.COM.BR'),
            $this->estabelecimento('11111111', '0001', '11', 'PADARIA FECHADA', '08', 'SC', '8297', ['47', '33334444', '', ''], ''),
            $this->estabelecimento('22222222', '0001', '22', 'MERCADO CURITIBA', '02', 'PR', '7535', ['41', '32223333', '', ''], ''),
        ]);
        $this->zip($mes, 'Empresas0.zip', [
            [self::ACOUGUE, 'JOSÉ DA SILVA AÇOUGUE LTDA', '2062', '49', '1000,50', '01', ''],
            ['11111111', 'PADARIA FECHADA LTDA', '2062', '49', '0,00', '01', ''],
            ['22222222', 'MERCADO CURITIBA LTDA', '2062', '49', '0,00', '03', ''],
            ['33333333', 'OUTRA EMPRESA', '2062', '49', '0,00', '05', ''],
        ]);
        $this->zip($mes, 'Socios0.zip', [
            [self::ACOUGUE, '2', 'GERSON HOFFMANN', '***240659**', '49', '20050518', '', '***000000**', '', '00', '6'],
            [self::ACOUGUE, '2', 'MITZI HARTMANN', '***126339**', '22', '20080509', '', '***000000**', '', '00', '5'],
            ['22222222', '2', 'JOAO PEREIRA', '***111222**', '49', '20100101', '', '***000000**', '', '00', '4'],
        ]);
        $this->zip($mes, 'Simples.zip', [
            [self::ACOUGUE, 'S', '20070701', '00000000', 'S', '20090701', '00000000'],
            ['33333333', 'N', '20070701', '20070701', 'N', '00000000', '00000000'],
        ]);
    }

    /** @param array{0: string, 1: string, 2: string, 3: string} $phones ddd1, tel1, ddd2, tel2 */
    private function estabelecimento(string $basico, string $ordem, string $dv, string $fantasia, string $situacao, string $uf, string $municipio, array $phones, string $email): array
    {
        return [
            $basico, $ordem, $dv, '1', $fantasia, $situacao, '20170210', '01', '', '', '20050518', '4722901', '', 'RUA', 'TUCANEIRA',
            '30', '', 'CENTRO', '88350000', $uf, $municipio, $phones[0], $phones[1], $phones[2], $phones[3], '', '', $email, '', '',
        ];
    }

    private function zip(string $mes, string $name, array $rows): void
    {
        File::ensureDirectoryExists("{$this->dir}/{$mes}");

        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(';', array_map(fn (string $v) => '"' . str_replace('"', '""', $v) . '"', $row)) . "\n";
        }

        $zip = new ZipArchive();
        $zip->open("{$this->dir}/{$mes}/{$name}", ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('K3241.K03200Y0.D60912.' . strtoupper(pathinfo($name, PATHINFO_FILENAME)), mb_convert_encoding($csv, 'ISO-8859-1', 'UTF-8'));
        $zip->close();
    }
}
