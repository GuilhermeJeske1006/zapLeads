<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\LeadContactOutcome;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactSourcesReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_rate_by_source(): void
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        foreach ([['indicacao', 'dono', 95], ['indicacao', 'dono', 95], ['google_places', 'empresa', 25], ['google_places', 'dono', 50], ['cnpj_receita_mei', 'dono', 85]] as [$origem, $resultado, $confianca]) {
            LeadContactOutcome::create(['empresa_id' => $empresa->id, 'origem' => $origem, 'resultado' => $resultado, 'confianca' => $confianca]);
        }
        LeadContactOutcome::create(['empresa_id' => $other->id, 'origem' => 'linktree', 'resultado' => 'empresa']);

        $this->artisan('leads:contact-sources', ['--empresa' => $empresa->id])
            ->expectsTable(['Source', 'Weight', 'Owner', 'Company', 'Owner rate', 'Avg score'], [
                ['indicacao', 70, 2, 0, '100%', 95],
                ['google_places', 25, 1, 1, '50%', 38],
                ['cnpj_receita_mei', 60, 1, 0, '100%', 85],
            ])
            ->assertSuccessful();
    }

    public function test_nothing_recorded_yet(): void
    {
        $this->artisan('leads:contact-sources')->expectsOutputToContain('No outcomes yet')->assertSuccessful();
    }
}
