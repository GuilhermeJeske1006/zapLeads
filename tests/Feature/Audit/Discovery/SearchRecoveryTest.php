<?php

namespace Tests\Feature\Audit\Discovery;

use App\Jobs\FindInternetLeadsJob;
use App\Models\ProspectingSearch;
use App\Services\Autopilot\AutopilotSupervisor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class SearchRecoveryTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    /** The person searched in another town; the recovered job must not fall back to the company's address. */
    public function test_recovered_search_keeps_the_chosen_location(): void
    {
        Queue::fake();
        Notification::fake();
        $empresa = $this->empresa(['piloto_ativo' => true]);
        $search = ProspectingSearch::create([
            'empresa_id' => $empresa->id, 'descricao_empresa' => 'Sistema', 'tipo_cliente' => 'barbearias',
            'latitude' => -26.9078, 'longitude' => -48.6619, 'radius_km' => 5, 'local_label' => 'Itajaí, Santa Catarina',
            'status' => 'running', 'keywords' => [], 'filtros' => [],
        ]);
        DB::table('prospecting_searches')->where('id', $search->id)->update(['updated_at' => now()->subHours(4)]);

        app(AutopilotSupervisor::class)->supervise($empresa);

        Queue::assertPushed(FindInternetLeadsJob::class, 1);
        Queue::assertPushed(FindInternetLeadsJob::class, fn ($job) => $job->searchId === $search->id
            && $job->customLat !== null && abs($job->customLat - -26.9078) < 0.001
            && $job->customLocationLabel !== '');
    }
}
