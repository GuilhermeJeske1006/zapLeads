<?php

namespace Tests\Feature;

use App\Models\ApiUsage;
use App\Models\LeadMilestone;
use App\Models\ProspectingSearch;
use App\Services\Metrics\FunnelReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class ProspectingSegmentsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_cohort_costs_are_not_multiplied_by_segments_and_other_tenants_are_excluded(): void
    {
        $empresa = $this->empresa();
        $search = ProspectingSearch::create(['empresa_id' => $empresa->id, 'descricao_empresa' => 'Sistema de agenda', 'tipo_cliente' => 'Salões', 'radius_km' => 5, 'status' => 'done']);
        $first = $this->lead($empresa, ['prospecting_search_id' => $search->id, 'external_source' => 'receita', 'cidade' => 'Brusque', 'dossie' => ['cnae' => '9602-5/01'], 'porte' => 'MEI', 'is_mei' => true]);
        $second = $this->lead($empresa, ['prospecting_search_id' => $search->id, 'external_source' => 'overture', 'cidade' => 'Blumenau', 'dossie' => ['cnae' => '9602501']]);
        LeadMilestone::record($first, 'compareceu');
        LeadMilestone::record($first, 'convertidos');
        LeadMilestone::record($first, 'compareceu'); // duplicate event must not change denominator
        $this->usage($empresa->id, $search->id, null, 4);
        $this->usage($empresa->id, $search->id, $first->id, 1);
        $foreign = $this->empresa();
        $this->usage($foreign->id, $search->id, $first->id, 100);
        $this->lead($foreign, ['external_source' => 'receita']);

        $report = app(FunnelReport::class);
        $rows = collect($report->segments($empresa))->keyBy('segment');
        $this->assertCount(2, $rows);
        $this->assertEquals(3, $rows['receita']['cost_per_attended']);
        $this->assertEquals(3, $rows['receita']['cost_per_won']);
        $this->assertNull($rows['overture']['cost_per_won']);
        $this->assertEquals(5, $rows->sum('cost_usd'));
        $this->assertCount(1, $report->segments($empresa, 'cnae'));
        $this->assertCount(2, $report->segments($empresa, 'city'));
        $this->assertSame('MEI', $report->segments($empresa, 'size')[0]['segment']);

        $second->forceFill(['created_at' => now()->subDays(40)])->save();
        $this->assertCount(1, $report->segments($empresa, 'source', 30));
        $this->assertCount(2, $report->segments($empresa, 'source', 30, $search->id));
    }

    private function usage(int $empresa, int $search, ?int $lead, float $cost): void
    {
        ApiUsage::create(['empresa_id' => $empresa, 'prospecting_search_id' => $search, 'lead_id' => $lead, 'origem' => 'busca', 'servico' => 'anthropic', 'sku' => 'test', 'quantidade' => 1, 'custo_usd' => $cost]);
    }
}
