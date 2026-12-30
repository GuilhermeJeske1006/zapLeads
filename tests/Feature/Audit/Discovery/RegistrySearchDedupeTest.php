<?php

namespace Tests\Feature\Audit\Discovery;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\User;
use App\Services\Prospecting\ReceitaProspecting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

/** A registry search must not create a second lead for a number the empresa already has. */
class RegistrySearchDedupeTest extends TestCase
{
    use RefreshDatabase, UsesReceitaDb;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReceitaDb();
        $this->receitaImportada(['SC']);
        Http::preventStrayRequests();
        Queue::fake();
        $this->empresa = Empresa::create([
            'user_id' => User::factory()->create()->id, 'nome' => 'Agenda', 'country' => 'BR',
            'descricao_empresa' => 'Sistema de agendamento', 'tipo_cliente_alvo' => 'Salões de beleza',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();
        parent::tearDown();
    }

    public function test_existing_customer_with_the_same_number_is_not_recreated_as_new_lead(): void
    {
        $customer = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Salão da Ana', 'telefone' => '+5547999998888',
            'source' => 'manual', 'status' => 'convertido',
        ]);
        // Registry phones come in the old 8-digit form.
        $this->receitaEstabelecimento('12345678000195', ['nome_fantasia' => 'Salao Ana', 'telefone1' => '4799998888']);

        app(ReceitaProspecting::class)->discover($this->search(), 10);

        $this->assertSame(1, Lead::where('empresa_id', $this->empresa->id)->where('telefone_e164', $customer->telefone_e164)->count());
    }

    public function test_discarded_lead_with_the_same_number_does_not_come_back_as_novo(): void
    {
        Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Barbearia Zé', 'telefone' => '+5547999998888',
            'source' => 'internet', 'status' => 'descartado',
        ]);
        $this->receitaEstabelecimento('12345678000195', ['telefone1' => '47999998888']);

        app(ReceitaProspecting::class)->discover($this->search(['apenas_novos' => true]), 10);

        $this->assertSame(0, Lead::where('empresa_id', $this->empresa->id)->where('status', 'novo')->count());
    }

    private function search(array $filtros = []): ProspectingSearch
    {
        return ProspectingSearch::create([
            'empresa_id' => $this->empresa->id, 'descricao_empresa' => 'Sistema de agendamento', 'tipo_cliente' => 'Salões',
            'radius_km' => 5, 'status' => 'queued', 'keywords' => [],
            'filtros' => ['fonte' => 'receita', 'uf' => 'SC', 'municipio' => 'Brusque', 'cnaes' => ['9602501']] + $filtros,
        ]);
    }
}
