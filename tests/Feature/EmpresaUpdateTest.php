<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The catalog URL (/loja/{slug}) must not change unless the user edits the slug. */
class EmpresaUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create([
            'user_id' => $this->user->id, 'nome' => 'Agenda Fácil', 'slug' => 'agenda-facil',
            'whatsapp' => '+55 47 99999-8888', 'endereco' => 'Rua XV, 100', 'cidade' => 'Blumenau',
        ]);
    }

    public function test_city_is_enough_for_location_and_omitted_address_is_preserved(): void
    {
        $contact = ['whatsapp' => '+55 47 99999-8888', 'cidade' => 'Blumenau'];
        $this->actingAs($this->user)->put(route('empresa.update'), $contact)->assertSessionHasNoErrors();
        $this->assertSame('Rua XV, 100', $this->user->empresa()->firstOrFail()->endereco);

        $this->put(route('empresa.update'), $contact + ['endereco' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->user->empresa()->firstOrFail()->endereco);
    }

    public function test_tenant_update_ignores_ai_persona_and_keeps_the_slug(): void
    {
        $this->actingAs($this->user)->put(route('empresa.update'), [
            'whatsapp' => '+55 47 99999-8888', 'endereco' => 'Rua XV, 100', 'cidade' => 'Blumenau',
            'ai_persona' => 'Você é a Ana.',
        ])->assertRedirect(route('empresa.edit'))->assertSessionHasNoErrors();

        $empresa = $this->user->empresa()->first();
        $this->assertSame(['agenda-facil', 'Agenda Fácil', null], [$empresa->slug, $empresa->nome, $empresa->ai_persona]);
    }

    public function test_main_form_can_be_saved_with_its_own_slug(): void
    {
        $this->actingAs($this->user)->put(route('empresa.update'), [
            'nome' => 'Agenda Fácil Pro', 'slug' => 'agenda-facil',
            'whatsapp' => '+55 47 99999-8888', 'endereco' => 'Rua XV, 100', 'cidade' => 'Blumenau',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Agenda Fácil Pro', $this->user->empresa()->first()->nome);
    }

    public function test_slug_of_another_empresa_is_refused(): void
    {
        Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra', 'slug' => 'outra']);

        $this->actingAs($this->user)->put(route('empresa.update'), [
            'slug' => 'outra', 'whatsapp' => '+55 47 99999-8888', 'endereco' => 'Rua XV, 100', 'cidade' => 'Blumenau',
        ])->assertSessionHasErrors('slug');
    }

    public function test_panel_appearance_is_saved_applied_and_isolated(): void
    {
        Storage::fake('public');
        $this->actingAs($this->user)->get(route('empresa.edit'))->assertOk()
            ->assertSee('name="painel_cor_primaria"', false)
            ->assertSee('name="painel_cor_fundo"', false)
            ->assertSee('name="painel_fonte"', false);

        $this->put(route('empresa.update'), [
            'whatsapp' => '+55 47 99999-8888', 'endereco' => 'Rua XV, 100', 'cidade' => 'Blumenau',
            'logo' => UploadedFile::fake()->image('agenda.png'),
            'painel_cor_primaria' => '#7623e5',
            'painel_cor_fundo' => '#f7c327',
            'painel_fonte' => 'Georgia',
        ])->assertRedirect(route('empresa.edit'))->assertSessionHasNoErrors();

        $empresa = $this->user->empresa()->firstOrFail();
        Storage::disk('public')->assertExists($empresa->logo);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('src="'.$empresa->logo_url.'"', false)
            ->assertSee('--brand-primary: #7623e5', false)
            ->assertSee('--panel-background: color-mix(in srgb, #f7c327 16%', false)
            ->assertSee('--font-inter: Georgia, ui-serif, serif', false);

        $this->get('/brand-config')->assertOk()
            ->assertJson(['primary_color' => '#16a34a'])
            ->assertDontSee($empresa->logo);

        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        EmpresaUser::create([
            'empresa_id' => $other->id, 'user_id' => $this->user->id, 'role' => EmpresaUser::ROLE_OPERATOR,
        ]);
        $this->post(route('tenant.switch'), ['empresa_id' => $other->id])->assertRedirect();
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('--brand-primary: #16a34a', false)
            ->assertDontSee($empresa->logo)
            ->assertDontSee('--panel-background:', false)
            ->assertDontSee('--font-inter: Georgia', false);

        $this->withSession(['active_tenant_id' => $empresa->id]);
        $this->user->forceFill(['is_master_admin' => true])->save();
        $this->get(route('admin.operations.index'))->assertOk()
            ->assertSee('--brand-primary: #16a34a', false)
            ->assertDontSee($empresa->logo)
            ->assertDontSee('--font-inter: Georgia', false);
    }

    public function test_panel_appearance_rejects_invalid_values_and_can_be_reset(): void
    {
        $empresa = $this->user->empresa()->firstOrFail();
        $empresa->update([
            'painel_cor_primaria' => '#7623e5',
            'painel_cor_fundo' => '#f7c327',
            'painel_fonte' => 'Georgia',
        ]);
        $details = ['whatsapp' => $empresa->whatsapp, 'endereco' => $empresa->endereco, 'cidade' => $empresa->cidade];

        $this->actingAs($this->user)->put(route('empresa.update'), $details + [
            'painel_cor_primaria' => 'red',
            'painel_cor_fundo' => '#12345678',
            'painel_fonte' => 'Custom',
        ])->assertSessionHasErrors(['painel_cor_primaria', 'painel_cor_fundo', 'painel_fonte']);
        $this->assertSame('#7623e5', $empresa->fresh()->painel_cor_primaria);

        $this->put(route('empresa.update'), $details + [
            'painel_cor_primaria' => '',
            'painel_cor_fundo' => '',
            'painel_fonte' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame([
            'painel_cor_primaria' => null, 'painel_cor_fundo' => null, 'painel_fonte' => null,
        ], $empresa->fresh()->only(['painel_cor_primaria', 'painel_cor_fundo', 'painel_fonte']));
    }
}
