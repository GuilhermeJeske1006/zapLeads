<?php

namespace Tests\Feature\Enrichment;

use App\Jobs\EnrichLeadJob;
use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class EnrichFromReceitaTest extends TestCase
{
    use RefreshDatabase, UsesReceitaDb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReceitaDb();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();
        parent::tearDown();
    }

    public function test_it_refuses_to_run_without_an_imported_copy(): void
    {
        $this->artisan('leads:enrich-receita')->assertFailed();
    }

    public function test_it_finds_the_company_and_its_decision_maker_without_ai(): void
    {
        $lead = $this->barbearia();

        $this->artisan('leads:enrich-receita', ['--agora' => true])->assertSuccessful();

        $lead->refresh();
        $this->assertSame('12345678000195', $lead->cnpj);
        $this->assertSame('Joao da Silva', $lead->decisor_nome);
        $this->assertSame(0, ApiUsage::count());
    }

    public function test_it_queues_free_jobs_once_per_lead_and_copy(): void
    {
        Queue::fake();
        $lead = $this->barbearia();

        $this->artisan('leads:enrich-receita')->assertSuccessful();
        // Still waiting in the queue: a second run adds nothing.
        $this->artisan('leads:enrich-receita')->assertSuccessful();

        Queue::assertPushed(EnrichLeadJob::class, 1);
        Queue::assertPushed(EnrichLeadJob::class, fn (EnrichLeadJob $job) => $job->free && $job->leadId === $lead->id);

        // Already crossed with this copy.
        $lead->update(['enrichment_status' => 'done', 'enriched_at' => now()->addMinute()]);
        $this->artisan('leads:enrich-receita', ['--todos' => true])->assertSuccessful();
        Queue::assertPushed(EnrichLeadJob::class, 1);
    }

    private function barbearia(): Lead
    {
        $this->receitaImportada();
        $this->receitaEstabelecimento(
            '12345678000195',
            ['nome_fantasia' => 'BARBEARIA DO JOAO', 'telefone1' => '4799998888'],
            socios: [['nome' => 'JOAO DA SILVA']],
        );

        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Minha Empresa']);
        return Lead::create([
            'empresa_id' => $empresa->id,
            'nome'       => 'Barbearia do João',
            'telefone'   => '(47) 99999-8888',
            'source'     => 'internet',
            'endereco'   => 'Rua Exemplo, 100 - Centro, Brusque - SC, 88350-000, Brasil',
        ]);
    }
}
