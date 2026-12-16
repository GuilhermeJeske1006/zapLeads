<?php

namespace Tests\Feature\Auth;

use App\Livewire\Onboarding\EmpresaStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_redirects_to_onboarding(): void
    {
        $response = $this->get('/register');

        $response->assertRedirect(route('onboarding.register'));
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('onboarding.register'));

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('onboarding.empresa', absolute: false));
    }

    public function test_company_registration_opens_the_dashboard_without_payment(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('onboarding.empresa'));

        Livewire::test(EmpresaStep::class)
            ->set('nome', 'Minha Empresa')
            ->set('whatsapp', '+5511999999999')
            ->call('salvar')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard'));

        $this->assertNotNull($user->fresh()->onboarding_completed_at);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_existing_company_can_access_the_dashboard_with_onboarding_pending(): void
    {
        $user = User::factory()->create();
        $user->empresa()->create(['nome' => 'Empresa Existente']);

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_billing_endpoints_are_unavailable(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/onboarding/plano')->assertNotFound();
        $this->get('/onboarding/pagamento')->assertNotFound();
        $this->post('/onboarding/pagamento')->assertNotFound();
        $this->get('/assinatura')->assertNotFound();
        $this->post('/assinatura/cancelar')->assertNotFound();
        $this->get('/admin/assinaturas')->assertNotFound();
        $this->post('/webhook/stripe')->assertNotFound();
    }
}
