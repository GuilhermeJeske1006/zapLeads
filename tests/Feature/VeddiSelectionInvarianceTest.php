<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Services\Autopilot\AutopilotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/**
 * The Veddi playbook changes how a selected lead is talked to, never which leads are selected:
 * the same data and clock give the same ids, order and scores. The expected list was recorded on
 * the code before the playbook existed.
 */
class VeddiSelectionInvarianceTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const EXPECTED = [
        ['Cantina B', 95], ['Pizzaria A', 90], ['Lanche D', 90], ['Sushi H', 60],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'America/Sao_Paulo'));
    }

    public function test_selection_is_the_same_with_and_without_the_veddi_playbook(): void
    {
        $empresa = $this->scenario();
        $before = $this->selected($empresa);
        $this->assertSame(self::EXPECTED, $before);

        if (\Illuminate\Support\Facades\Schema::hasColumn('empresas', 'playbook_prospeccao')) {
            $empresa->forceFill(['playbook_prospeccao' => [
                'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
                'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
            ]])->save();
            $this->assertSame($before, $this->selected($empresa->fresh()));
        }
    }

    /** @return list<array{string, int}> */
    private function selected(Empresa $empresa): array
    {
        return app(AutopilotService::class)->candidates($empresa)
            ->map(fn ($lead) => [$lead->fresh()->nome, (int) $lead->lead_score])->values()->all();
    }

    private function scenario(): Empresa
    {
        $empresa = $this->empresa(['nome' => 'Veddi']);
        $this->channel($empresa);
        $lead = fn (string $nome, int $score, array $extra = []) => $this->lead($empresa, $extra + ['nome' => $nome, 'lead_score' => $score]);

        $lead('Pizzaria A', 90);
        $lead('Cantina B', 95);
        $lead('Fraco C', 99, ['ai_insights' => ['match_score' => 40]]);
        $lead('Lanche D', 90);
        $lead('Abordado E', 98, ['status' => 'abordado']);
        $lead('Saiu F', 97, ['opted_out_at' => now()]);
        $talking = $lead('Conversa G', 96);
        Conversation::create(['empresa_id' => $empresa->id, 'telefone' => $talking->telefone_e164, 'status' => 'active']);
        $lead('Sushi H', 60);
        $lead('Repetido I', 50, ['telefone' => $talking->telefone]);

        return $empresa->fresh();
    }
}
