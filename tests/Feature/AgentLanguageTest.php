<?php

namespace Tests\Feature;

use App\Livewire\Platform\AgentsManager;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Agents\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_an_agent_preserves_company_language_unless_overridden(): void
    {
        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $admin->forceFill(['is_master_admin' => true])->save();
        $empresa = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Clínica',
            'slug' => 'clinica',
            'locale' => 'es',
            'ativo' => true,
        ]);
        $agent = app(AgentService::class)->create($empresa, 'Atendimento', [
            'instrucoes' => 'Responda de forma objetiva.',
        ]);

        $editor = Livewire::actingAs($admin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->assertSee('Empresa (Espanhol)')
            ->assertSet('idioma', '')
            ->set('agentNome', 'Recepção')
            ->call('saveAndPublish')
            ->assertHasNoErrors();
        $this->assertNull($agent->refresh()->publishedVersion()->config['idioma']);

        $editor->set('idioma', 'pt_BR')->call('saveAndPublish')->assertHasNoErrors();
        $this->assertSame('pt_BR', $agent->refresh()->publishedVersion()->config['idioma']);

        $editor->set('idioma', '')->call('saveAndPublish')->assertHasNoErrors();
        $this->assertNull($agent->refresh()->publishedVersion()->config['idioma']);
    }
}
