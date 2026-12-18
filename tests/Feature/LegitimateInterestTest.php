<?php

namespace Tests\Feature;

use App\Livewire\Autopilot\AutopilotPanel;
use App\Models\ContactPermission;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\OutreachDraft;
use App\Services\Autopilot\AutopilotService;
use App\Services\Prospecting\ContactPermissionService;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class LegitimateInterestTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['prospecting.require_permission' => true]);
        $this->empresa = $this->empresa();
    }

    public function test_a_public_business_number_may_be_prospected_once_the_empresa_confirms_it(): void
    {
        $lead = $this->prospect('overture');

        $this->assertTrue($this->permissions()->blocks($this->empresa->id, $lead->telefone_e164));
        $this->assertNull($this->permissions()->prospectingBasis($this->empresa->id, $lead->telefone_e164));

        $this->turnOn();

        $this->assertFalse($this->permissions()->blocks($this->empresa->id, $lead->telefone_e164));
        $this->assertFalse($this->permissions()->allows($this->empresa->id, $lead->telefone_e164));
        $this->assertSame('legitimo_interesse', $this->permissions()->prospectingBasis($this->empresa->id, $lead->telefone_e164));
        // Campaigns still need consent.
        $this->assertTrue($this->permissions()->blocks($this->empresa->id, $lead->telefone_e164, ContactPermission::PURPOSE_MARKETING));
    }

    public function test_a_source_listed_among_other_origins_counts_too(): void
    {
        $lead = $this->prospect('cnpj_socio', ['cnpj_socio', 'website_tel']);
        $this->turnOn();

        $this->assertFalse($this->permissions()->blocks($this->empresa->id, $lead->telefone_e164));
    }

    public function test_a_partners_number_or_a_catalog_lead_still_needs_a_permission(): void
    {
        $this->turnOn();
        $partner = $this->prospect('cnpj_socio');
        $catalog = $this->prospect('overture', source: 'catalogo');

        $this->assertTrue($this->permissions()->blocks($this->empresa->id, $partner->telefone_e164));
        $this->assertTrue($this->permissions()->blocks($this->empresa->id, $catalog->telefone_e164));
        $this->assertNull($this->permissions()->prospectingBasis($this->empresa->id, $partner->telefone_e164));
    }

    public function test_an_opt_out_blocks_for_good_until_a_new_permission(): void
    {
        $lead = $this->prospect('overture');
        $this->turnOn();

        $this->permissions()->revoke($this->empresa->id, $lead->telefone_e164, ContactPermission::COMMERCIAL_PURPOSES);

        $this->assertTrue($this->permissions()->blocks($this->empresa->id, $lead->telefone_e164));
        $marker = ContactPermission::where('telefone_e164', $lead->telefone_e164)->where('purpose', ContactPermission::PURPOSE_PROSPECTING)->sole();
        $this->assertSame(ContactPermission::SOURCE_OPT_OUT, $marker->source);
        $this->assertNotNull($marker->revoked_at);

        $this->permissions()->grant($this->empresa, $lead->telefone_e164, 'written_request', 'Pediu por escrito para voltar a receber contato.');

        $this->assertFalse($this->permissions()->blocks($this->empresa->id, $lead->telefone_e164));
        $this->assertSame('consentimento', $this->permissions()->prospectingBasis($this->empresa->id, $lead->telefone_e164));
    }

    public function test_the_autopilot_counts_public_business_numbers_as_authorized(): void
    {
        $this->prospect('overture');
        $this->prospect('cnpj_socio');

        $this->assertSame(0, $this->funnel()['authorized']);

        $this->turnOn();
        $this->assertSame(1, $this->funnel()['authorized']);

        Lead::where('empresa_id', $this->empresa->id)->get()->each(fn (Lead $lead) => $this->permissions()
            ->revoke($this->empresa->id, $lead->telefone_e164, ContactPermission::COMMERCIAL_PURPOSES));
        $this->assertSame(0, $this->funnel()['authorized']);
    }

    public function test_the_attempt_records_its_legal_basis(): void
    {
        $lead = $this->prospect('overture');
        $this->turnOn();

        $draft = OutreachDraft::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id,
            'texto_final' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?', 'status' => 'draft',
        ]);
        $attempt = app(OutreachService::class)->markAssisted($draft, 'Oi! Vocês ainda marcam horário só pelo WhatsApp?');

        $this->assertSame('legitimo_interesse', $attempt->base_legal);
    }

    public function test_the_panel_records_who_confirmed_it_and_clears_it_when_turned_off(): void
    {
        $this->actingAs($this->empresa->user);
        $component = Livewire::test(AutopilotPanel::class, ['empresa' => $this->empresa])->call('alternarLegitimoInteresse');

        $empresa = $this->empresa->fresh();
        $this->assertNotNull($empresa->legitimo_interesse_em);
        $this->assertSame($this->empresa->user_id, $empresa->legitimo_interesse_por);
        $this->assertSame(config('prospecting.legitimate_interest_version'), $empresa->legitimo_interesse_versao);

        $component->call('alternarLegitimoInteresse');

        $empresa->refresh();
        $this->assertNull($empresa->legitimo_interesse_em);
        $this->assertNull($empresa->legitimo_interesse_por);
        $this->assertNull($empresa->legitimo_interesse_versao);
    }

    /** A lead whose primary number came from $origem, without any recorded permission. */
    private function prospect(string $origem, ?array $origens = null, string $source = 'internet'): Lead
    {
        $lead = $this->lead($this->empresa, ['source' => $source]);
        ContactPermission::where('telefone_e164', $lead->telefone_e164)->delete();
        LeadContact::create([
            'lead_id' => $lead->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'telefone',
            'valor' => $lead->telefone, 'valor_e164' => $lead->telefone_e164, 'origem' => $origem,
            'origens' => $origens ?? [$origem], 'confianca' => 80, 'is_primary' => true, 'tem_whatsapp' => true,
        ]);

        return $lead;
    }

    private function turnOn(): void
    {
        $this->empresa->forceFill(['legitimo_interesse_em' => now(), 'legitimo_interesse_versao' => 'test'])->save();
    }

    private function permissions(): ContactPermissionService
    {
        return app(ContactPermissionService::class);
    }

    private function funnel(): array
    {
        return app(AutopilotService::class)->selectionFunnel($this->empresa);
    }
}
