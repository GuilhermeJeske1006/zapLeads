<?php

namespace Tests\Feature;

use App\Models\ContactPermission;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\InboundMessageService;
use App\Services\Prospecting\ContactEligibility;
use App\Services\Prospecting\ContactPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Permission by purpose (validation item 3): who wrote first may be answered, not prospected. */
class PermissionPurposeTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private ContactPermissionService $permissions;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi', 'slug' => 'veddi', 'ativo' => true]);
        $this->permissions = app(ContactPermissionService::class);
    }

    public function test_purposes_are_independent(): void
    {
        $this->permissions->grant($this->empresa, '+5547992801006', 'written_request', 'Pediu por escrito para receber contato.',
            purposes: [ContactPermission::PURPOSE_PROSPECTING]);

        $this->assertTrue($this->permissions->allows($this->empresa->id, '+5547992801006'));
        $this->assertFalse($this->permissions->allows($this->empresa->id, '+5547992801006', ContactPermission::PURPOSE_MARKETING));
        $this->assertTrue($this->permissions->blocks($this->empresa->id, '+5547992801006', ContactPermission::PURPOSE_MARKETING));
        $this->assertSame('consentimento', ContactPermission::first()->base_legal);
    }

    public function test_commercial_revoke_keeps_support(): void
    {
        $this->permissions->grant($this->empresa, '+5547992801006', 'written_request', 'Pediu por escrito para receber contato.',
            purposes: [ContactPermission::PURPOSE_PROSPECTING, ContactPermission::PURPOSE_MARKETING]);
        $this->permissions->grant($this->empresa, '+5547992801006', 'conversa_iniciada', 'Escreveu primeiro para o comercial.',
            purposes: [ContactPermission::PURPOSE_SUPPORT]);

        $this->permissions->revoke($this->empresa->id, '+5547992801006', ContactPermission::COMMERCIAL_PURPOSES);

        $this->assertFalse($this->permissions->allows($this->empresa->id, '+5547992801006'));
        $this->assertFalse($this->permissions->allows($this->empresa->id, '+5547992801006', ContactPermission::PURPOSE_MARKETING));
        $this->assertTrue($this->permissions->allows($this->empresa->id, '+5547992801006', ContactPermission::PURPOSE_SUPPORT));
    }

    public function test_a_conversation_the_contact_started_never_grants_prospecting(): void
    {
        $this->expectException(ValidationException::class);
        $this->permissions->grant($this->empresa, '+5547992801006', 'conversa_iniciada', 'Escreveu primeiro para o comercial.',
            purposes: [ContactPermission::PURPOSE_PROSPECTING]);
    }

    public function test_a_form_needs_the_accepted_text_and_its_version(): void
    {
        $this->expectException(ValidationException::class);
        $this->permissions->grant($this->empresa, '+5547992801006', 'formulario_externo', 'Formulário do site em 10/12.');
    }

    public function test_inbound_first_message_records_support_evidence_only(): void
    {
        $channel = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => 'acc', 'provider_token' => 'tok', 'nome' => 'Lia', 'numero' => '+5547999990000', 'ativo' => true]);
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria', 'telefone' => '+55 47 99280-1006']);

        config(['prospecting.require_permission' => true]);
        app(InboundMessageService::class)->store($channel, '+5547992801006', 'Oi, quero saber do sistema', 'wamid-1', null, dispatchAutoReply: false);

        $this->assertTrue($this->permissions->allows($this->empresa->id, '+5547992801006', ContactPermission::PURPOSE_SUPPORT));
        $this->assertSame('conversa_iniciada', ContactPermission::first()->source);
        $this->assertSame('permission_required', app(ContactEligibility::class)->reason($lead, Conversation::first()));
    }

    public function test_permission_is_required_in_production_whatever_the_setting(): void
    {
        config(['prospecting.require_permission' => false]);
        $this->assertFalse(ContactPermissionService::required());

        $this->app['env'] = 'production';
        $this->assertTrue(ContactPermissionService::required());
        $this->app['env'] = 'testing';
    }

    public function test_opt_in_page_records_the_text_and_purposes(): void
    {
        $this->get('/autorizar/veddi')->assertOk()->assertSee('Veddi');

        $this->post('/autorizar/veddi', [
            'nome' => 'Ana', 'telefone' => '(47) 99280-1006', 'negocio' => 'Pizzaria da Ana',
            'aceite' => '1', 'marketing' => '1', 'versao' => config('prospecting.optin_text_version'),
        ])->assertRedirect('/autorizar/veddi');

        $lead = Lead::where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->assertSame('Pizzaria da Ana', $lead->nome);
        $this->assertTrue($this->permissions->allows($this->empresa->id, $lead->telefone_e164));
        $this->assertTrue($this->permissions->allows($this->empresa->id, $lead->telefone_e164, ContactPermission::PURPOSE_MARKETING));
        $permission = ContactPermission::where('purpose', 'prospecting')->first();
        $this->assertSame(['landing', config('prospecting.optin_text_version')], [$permission->source, $permission->versao_texto]);
        $this->assertStringContainsString('Autorizo Veddi', $permission->texto_aceito);
    }

    public function test_opt_in_without_acceptance_records_nothing(): void
    {
        $this->post('/autorizar/veddi', ['nome' => 'Ana', 'telefone' => '(47) 99280-1006', 'versao' => config('prospecting.optin_text_version')])
            ->assertSessionHasErrors('aceite');

        $this->assertDatabaseCount('contact_permissions', 0);
        $this->assertDatabaseCount('leads', 0);
    }
}
