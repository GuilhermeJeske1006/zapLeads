<?php

namespace Tests\Feature;

use App\Events\NewMessageReceived;
use App\Jobs\AutoRespondJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\LeadContactOutcome;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Indicação pela conversa: the company passes the owner's number on, the owner confirmed by name. */
class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '+554733334444';
    private const OWNER = '+5547996918841';

    private Empresa $empresa;
    private WhatsAppChannel $channel;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([GenerateOutreachDraftJob::class, AutoRespondJob::class]);
        Event::fake([NewMessageReceived::class]);
        // Every number asked about has WhatsApp; the company's as a business profile.
        $this->fakeWuzapi(['wuzapi.test/user/check' => fn (Request $request) => Http::response(['code' => 200, 'success' => true, 'data' => [
            'Users' => array_map(fn (string $phone) => [
                'IsInWhatsapp' => true, 'JID' => "{$phone}@s.whatsapp.net", 'Query' => $phone,
                'VerifiedName' => "+{$phone}" === self::COMPANY ? 'Studio Bella' : '',
            ], $request['Phone']),
        ]])]);

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $this->channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => 'acc_1', 'provider_token' => 'token-acc_1', 'nome' => 'Vendas',
            'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true, 'status' => 'ready',
        ]);

        // Enriched: only the company's landline, a business WhatsApp. The first message asked for the owner.
        $this->lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 3333-4444', 'source' => 'internet',
            'status' => 'abordado', 'decisor_nome' => 'CARLA SOUZA DA SILVA', 'decisor_cargo' => 'Sócio-Administrador',
            'estrategia' => 'pedir_indicacao', 'enrichment_status' => 'done', 'contact_confidence' => 25,
        ]);
        LeadContact::create([
            'lead_id' => $this->lead->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '(47) 3333-4444',
            'valor_e164' => self::COMPANY, 'line_type' => 'fixed', 'origem' => 'google_places', 'origens' => ['google_places'],
            'tem_whatsapp' => true, 'business_name' => 'Studio Bella', 'confianca' => 25, 'is_primary' => true, 'evidencia' => 'Google Maps',
        ]);
        $first = OutreachDraft::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'status' => 'sent', 'etapa' => 0,
            'texto_final' => 'Oi! Com quem falo sobre a agenda do Studio Bella?', 'dor_hipotese' => 'Clientes desistem sem resposta',
        ]);
        OutreachAttempt::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'outreach_draft_id' => $first->id,
            'canal' => 'api', 'mensagem' => $first->texto_final, 'variante' => 'roteamento', 'etapa' => 0,
        ]);
    }

    public function test_a_number_typed_in_the_companys_reply_becomes_the_owners_contact(): void
    {
        $this->receive(self::COMPANY, 'Oi! Fala com a Carla, ela que cuida disso: 47 99691-8841', 'Studio Bella');

        $lead = $this->lead->fresh();
        // indicação 70 + mobile 15 + a person's WhatsApp 10
        $this->assertSame([self::OWNER, 95, 'direto'], [$lead->telefone_e164, $lead->contact_confidence, $lead->estrategia]);
        $referred = $lead->contacts()->where('valor_e164', self::OWNER)->sole();
        $this->assertSame(['indicacao', true, true, true], [$referred->origem, $referred->provavel_decisor, $referred->tem_whatsapp, $referred->is_primary]);
        $this->assertSame('(47) 3333-4444: "Oi! Fala com a Carla, ela que cuida disso: 47 99691-8841"', $referred->evidencia);

        // The message to the owner waits for review; the company's number was the company's.
        $draft = OutreachDraft::where('status', 'generating')->sole();
        $this->assertTrue($draft->indicacao);
        Queue::assertPushed(GenerateOutreachDraftJob::class, fn ($job) => $job->draftId === $draft->id);
        $this->assertSame([['google_places', 'empresa', 25]], LeadContactOutcome::get()->map(fn ($o) => [$o->origem, $o->resultado, $o->confianca])->all());
        $this->assertSame('respondeu', $lead->status);
    }

    /** The conversation our own send opened carries the lead's id. */
    public function test_the_referral_is_read_in_a_conversation_already_tied_to_the_lead(): void
    {
        Conversation::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'telefone' => self::COMPANY, 'status' => 'active', 'whatsapp_channel_id' => $this->channel->id]);

        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');

        $this->assertSame(self::OWNER, $this->lead->fresh()->telefone_e164);
    }

    public function test_a_contact_card_and_a_number_without_area_code_are_read_too(): void
    {
        $this->receive(self::COMPANY, 'Cartão de contato: Carla Souza — (47) 99691-8841', 'Studio Bella');
        $this->assertSame(self::OWNER, $this->lead->fresh()->telefone_e164);

        $other = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Barbearia', 'telefone' => '(47) 3222-1111', 'source' => 'internet']);
        $this->receive('+554732221111', 'o celular do dono é 98888-7777', 'Barbearia');
        $this->assertSame('+5547988887777', $other->fresh()->telefone_e164);
    }

    public function test_the_owner_is_confirmed_by_their_whatsapp_profile_name(): void
    {
        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');

        $this->receive(self::OWNER, 'Oi, sou eu sim. Do que se trata?', 'Carla Souza');

        $lead = $this->lead->fresh();
        $owner = $lead->contacts()->where('valor_e164', self::OWNER)->sole();
        $this->assertSame([100, true], [$owner->confianca, $owner->is_primary]);
        $this->assertNotNull($owner->dono_confirmado_em);
        $this->assertNotNull($lead->dono_confirmado_em);
        $this->assertSame([100, 'direto', 'respondeu'], [$lead->contact_confidence, $lead->estrategia, $lead->status]);
        $this->assertSame(['dono', 95], [
            LeadContactOutcome::where('origem', 'indicacao')->value('resultado'), LeadContactOutcome::where('origem', 'indicacao')->value('confianca'),
        ]);
    }

    public function test_a_number_the_registry_found_is_confirmed_too(): void
    {
        $this->lead->contacts()->sole()->update(['valor_e164' => self::OWNER, 'valor' => '(47) 99691-8841', 'origem' => 'cnpj_receita_mei', 'origens' => ['cnpj_receita_mei']]);
        $this->lead->update(['telefone' => '(47) 99691-8841', 'decisor_nome' => null]);
        $this->lead->socios()->create(['empresa_id' => $this->empresa->id, 'nome' => 'MARIA CARLA SOUZA', 'tipo' => 'pf', 'origem' => 'receita']);

        $this->receive(self::OWNER, 'Oi', 'Dra. Carla Souza 💅');

        $this->assertNotNull($this->lead->fresh()->dono_confirmado_em);
        $this->assertSame('dono', LeadContactOutcome::where('origem', 'cnpj_receita_mei')->value('resultado'));
    }

    public function test_another_name_on_the_profile_confirms_nothing(): void
    {
        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');

        $this->receive(self::OWNER, 'Oi, sou a gerente', 'Carla Mendes');

        $this->assertNull($this->lead->fresh()->dono_confirmado_em);
        $this->assertSame(95, $this->lead->fresh()->contact_confidence);
        $this->assertSame(0, LeadContactOutcome::where('resultado', 'dono')->count());
    }

    public function test_a_number_the_owner_types_is_not_a_referral(): void
    {
        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');
        $this->receive(self::OWNER, 'Oi, sou eu', 'Carla');

        $this->receive(self::OWNER, 'Meu fixo é 47 3222-1111', 'Carla');

        $this->assertNull($this->lead->contacts()->where('valor_e164', '+554732221111')->first());
    }

    public function test_no_referral_from_an_opt_out_our_numbers_or_a_message_without_numbers(): void
    {
        $this->receive(self::COMPANY, 'Obrigado, vou ver com ela.', 'Studio Bella');
        $this->receive(self::COMPANY, 'Pode responder neste mesmo, 47 3333-4444, ou no 47 90000-0001', 'Studio Bella');
        Http::assertNothingSent();

        $this->receive(self::COMPANY, 'Não tenho interesse, me tire da lista. Liga pra 47 99691-8841', 'Studio Bella');

        $this->assertSame(1, $this->lead->contacts()->count());
        $this->assertSame(0, OutreachDraft::where('indicacao', true)->count());
    }

    public function test_a_referred_number_without_whatsapp_gets_no_message(): void
    {
        $this->fakeWuzapi(['wuzapi.test/user/check' => Http::response(['code' => 200, 'success' => true, 'data' => ['Users' => [
            ['IsInWhatsapp' => false, 'JID' => '', 'Query' => '5547996918841', 'VerifiedName' => ''],
        ]]])]);

        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');

        $this->assertSame(self::COMPANY, $this->lead->fresh()->telefone_e164);
        $this->assertSame(0, $this->lead->contacts()->where('valor_e164', self::OWNER)->sole()->confianca);
        $this->assertSame(0, OutreachDraft::where('indicacao', true)->count());
    }

    public function test_the_message_to_the_referred_contact_and_its_own_cadence(): void
    {
        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');
        $draft = OutreachDraft::where('indicacao', true)->sole();

        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('gerarMensagemIndicacao')->once()
            ->withArgs(fn ($empresa, array $lead) => ($lead['indicado_pela_equipe'] ?? false) === true
                && !isset($lead['decisor_primeiro_nome']) && $lead['dor_hipotese'] === 'Clientes desistem sem resposta')
            ->andReturn('Oi! A equipe do Studio Bella me passou seu contato. Posso te mostrar como evitar clientes sem resposta?'));
        $outreach = app(OutreachService::class);

        $outreach->prepare($draft->fresh());

        $draft->refresh();
        $this->assertSame(['draft', 'indicacao'], [$draft->status, $draft->variante_escolhida]);
        $this->assertSame([['angulo' => 'indicacao', 'mensagem' => $draft->texto_final, 'gancho_usado' => null]], $draft->variantes);

        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, $draft->lead->fresh()->telefone_e164, 'written_request', 'Destinatário fictício autorizou previamente o contato.');
        $outreach->markAssisted($draft, $draft->texto_final);

        // The owner is approached now: the cold cadence runs again, counted from this message.
        $this->assertSame('abordado', $this->lead->fresh()->status);
        $this->assertSame('active', SequenceEnrollment::where('lead_id', $this->lead->id)->sole()->status);
    }

    public function test_referral_keeps_previous_context_and_channel_for_outreach_and_replies(): void
    {
        $this->channel->update(['is_default' => false]);
        WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Outro canal',
            'numero' => '+5547900000002', 'is_default' => true, 'ativo' => true, 'status' => 'ready',
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id,
            'telefone' => self::COMPANY, 'status' => 'active', 'whatsapp_channel_id' => $this->channel->id,
        ]);
        $conversation->messages()->create([
            'sender' => 'user', 'message' => 'Somos da Agenda Fácil. Como vocês confirmam os horários?',
            'type' => 'text', 'status' => 'sent',
        ]);
        $this->receive(self::COMPANY, 'Precisamos de lembretes para 12 profissionais. Fala com a Carla: 47 99691-8841', 'Studio Bella');
        $source = $conversation->messages()->latest('id')->first();
        $context = $this->lead->contacts()->where('valor_e164', self::OWNER)->sole()->indicacao_contexto;
        $this->assertSame($source->id, $context['message_id']);
        $this->assertSame(['nossa_empresa', 'contato_anterior'], array_column($context['historico'], 'autor'));
        $this->assertSame('Studio Bella', $context['empresa_indicadora']);
        $draft = OutreachDraft::where('indicacao', true)->sole();
        $this->assertSame($this->channel->id, $draft->whatsapp_channel_id);

        // Later messages must not change what was known when the referral was made.
        $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Mensagem posterior fora do contexto.', 'type' => 'text', 'status' => 'delivered',
        ]);
        app(\App\Services\Prospecting\ReferralService::class)->learnFrom($source);
        $this->assertSame($context, $this->lead->contacts()->where('valor_e164', self::OWNER)->sole()->indicacao_contexto);
        $this->assertSame(1, OutreachDraft::where('indicacao', true)->count());

        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('gerarMensagemIndicacao')->once()
            ->withArgs(fn (array $empresa, array $lead) => $empresa['nome'] === 'Agenda Fácil'
                && $lead['contexto_indicacao'] === $context)
            ->andReturn('Oi! Sou da Agenda Fácil. O Studio Bella passou seu contato sobre lembretes para 12 profissionais. Podemos conversar?'));
        $outreach = app(OutreachService::class);
        $outreach->prepare($draft);
        $this->assertSame('draft', $draft->fresh()->status);
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, $draft->lead->fresh()->telefone_e164, 'written_request', 'Destinatário fictício autorizou previamente o contato.');
        $outreach->markAssisted($draft->fresh(), $draft->fresh()->texto_final);

        $this->receive(self::OWNER, 'Pode explicar?', null);
        $ownerConversation = Conversation::where('empresa_id', $this->empresa->id)->where('telefone_e164', self::OWNER)->sole();
        $playbook = \App\Services\Prospecting\ReplyPlaybook::for($ownerConversation);
        $this->assertStringContainsString('12 profissionais', $playbook['system']);
        $this->assertStringContainsString('12 profissionais', $playbook['sources']);
        // The referral context stays as it was when the number was given. What was said afterwards reaches the
        // owner's prompt only as history of the company's conversation, labelled as someone else's words.
        $this->assertStringNotContainsString('"mensagem":"Mensagem posterior fora do contexto."', $playbook['system']);
        $this->assertStringContainsString('contato: Mensagem posterior fora do contexto.', $playbook['system']);
        $this->assertStringContainsString('[conversa com a equipe da empresa', $playbook['system']);
        $this->assertNull(\App\Services\Prospecting\OutreachWriter::referralContext($this->lead->fresh(), self::COMPANY));
    }

    public function test_follow_ups_to_the_referred_contact_only_repeat_what_they_were_sent(): void
    {
        OutreachAttempt::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'canal' => 'api', 'mensagem' => 'Follow-up para a empresa', 'etapa' => 1]);
        OutreachAttempt::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'canal' => 'assisted', 'mensagem' => 'Oi! A equipe me passou seu contato.', 'variante' => 'indicacao', 'etapa' => 0]);
        $followUp = OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'status' => 'generating', 'etapa' => 1]);

        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('gerarFollowUp')->once()
            ->withArgs(fn ($empresa, $lead, $objetivo, array $historico) => $historico === ['Oi! A equipe me passou seu contato.'])
            ->andReturn('Um salão aqui de Blumenau parou de perder horário com lembrete automático.'));

        app(OutreachService::class)->prepare($followUp);

        $this->assertSame('draft', $followUp->fresh()->status);
    }

    public function test_audit_referral_is_sent_when_enabled_and_the_recipient_has_given_permission(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake([GenerateOutreachDraftJob::class, AutoRespondJob::class, \App\Jobs\SendOutreachDraftJob::class]);
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, self::OWNER, 'written_request', 'Destinatário fictício autorizou previamente o contato.');
        $this->empresa->update(['prospeccao_envio_automatico' => true]);
        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');
        $draft = OutreachDraft::where('indicacao', true)->sole();
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('gerarMensagemIndicacao')->once()
            ->andReturn('Oi! A equipe do Studio Bella me passou seu contato. Posso te mostrar como evitar clientes sem resposta?'));
        $outreach = app(OutreachService::class);
        (new GenerateOutreachDraftJob($draft->id))->handle($outreach);
        $draft->refresh();
        $this->assertSame('approved', $draft->status, (string) $draft->erro);
        Queue::assertPushed(\App\Jobs\SendOutreachDraftJob::class);
        $this->travelTo($draft->scheduled_for);
        (new \App\Jobs\SendOutreachDraftJob($draft->id))->handle($outreach);
        $this->assertSame('sent', $draft->fresh()->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/send/text') && str_contains($request['Phone'], '5547996918841'));
    }

    public function test_the_referral_switch_sends_the_owners_message_without_the_general_auto_send(): void
    {
        $approved = $this->referralDraftStatus(referralAuto: true);
        $this->assertSame('approved', $approved);
    }

    public function test_without_the_referral_switch_the_owners_message_waits_for_review(): void
    {
        $this->assertSame('draft', $this->referralDraftStatus(referralAuto: false));
    }

    private function referralDraftStatus(bool $referralAuto): string
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake([GenerateOutreachDraftJob::class, AutoRespondJob::class, \App\Jobs\SendOutreachDraftJob::class]);
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, self::OWNER, 'written_request', 'Destinatário fictício autorizou previamente o contato.');
        $this->empresa->update(['prospeccao_envio_automatico' => false, 'indicacao_envio_automatico' => $referralAuto]);
        $this->receive(self::COMPANY, 'Fala com a Carla: 47 99691-8841', 'Studio Bella');
        $draft = OutreachDraft::where('indicacao', true)->sole();
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('gerarMensagemIndicacao')->once()
            ->andReturn('Oi! A equipe do Studio Bella me passou seu contato. Posso te mostrar como evitar clientes sem resposta?'));
        (new GenerateOutreachDraftJob($draft->id))->handle(app(OutreachService::class));

        return $draft->fresh()->status;
    }

    public function test_audit_explicit_identity_denial_overrides_matching_profile_name(): void
    {
        $this->receive(self::COMPANY, 'Não sou a Carla, este número agora é de outra pessoa.', 'Carla Souza');
        $this->assertNull($this->lead->fresh()->dono_confirmado_em, 'Negação explícita não deve confirmar identidade pelo perfil.');
    }

    public function test_audit_wrong_number_without_referral_is_stopped(): void
    {
        $this->receive(self::COMPANY, 'Número errado. Não conheço essa empresa nem a Carla.', 'João');
        $lead = $this->lead->fresh();
        $conversation = Conversation::where('telefone_e164', self::COMPANY)->sole();
        $this->assertTrue($lead->isOptedOut() || $lead->status === 'descartado' || !$conversation->botMayReply(), 'Número errado deve interromper contato automático.');
    }

    public function test_identity_denial_revokes_confirmation_and_survives_rescoring(): void
    {
        $this->empresa->update(['bot_ativo' => true]);
        $this->receive(self::COMPANY, 'Oi, sou eu', 'Carla Souza');
        $this->assertNotNull($this->lead->fresh()->dono_confirmado_em);
        $pending = OutreachDraft::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id,
            'status' => 'approved', 'texto_final' => 'Retorno pendente',
        ]);
        $sequence = \App\Models\Sequence::create(['empresa_id' => $this->empresa->id, 'nome' => 'Retorno', 'status' => 'active']);
        $enrollment = SequenceEnrollment::create([
            'sequence_id' => $sequence->id, 'lead_id' => $this->lead->id, 'status' => 'active', 'next_send_at' => now(),
        ]);
        Queue::fake([GenerateOutreachDraftJob::class, AutoRespondJob::class]);

        $this->receive(self::COMPANY, 'Não sou a Carla, este número agora é de outra pessoa.', 'Carla Souza');

        $lead = $this->lead->fresh();
        app(\App\Services\Enrichment\Steps\ContactResolverStep::class)->rescore($lead);
        $lead->save();
        $this->assertNull($lead->dono_confirmado_em);
        $this->assertNull($lead->contacts()->sole()->dono_confirmado_em);
        $this->assertSame(0, $lead->contact_confidence);
        $this->assertSame('skipped', $pending->fresh()->status);
        $this->assertSame('stopped', $enrollment->fresh()->status);
        Queue::assertNotPushed(AutoRespondJob::class);
        $plan = app(OutreachService::class)->deliveryPlan($pending->fresh());
        $this->assertSame('blocked', $plan['mode']);
    }

    public function test_wrong_recipient_can_refer_a_new_contact_without_opting_out_the_lead(): void
    {
        $this->receive(self::COMPANY, 'Não sou a Carla. Fala com ela: 47 99691-8841', 'Carla Souza');

        $lead = $this->lead->fresh();
        $this->assertSame(self::OWNER, $lead->telefone_e164);
        $this->assertFalse($lead->isOptedOut());
        $this->assertNull($lead->dono_confirmado_em);
        $this->assertSame('blocked', Conversation::where('telefone_e164', self::COMPANY)->sole()->status);
        $this->assertSame('generating', OutreachDraft::where('indicacao', true)->sole()->status);
        $this->assertSame(0, $lead->contacts()->where('valor_e164', self::COMPANY)->sole()->confianca);

        $this->receive(self::OWNER, 'Oi, sou eu', 'Carla Souza');
        $this->assertNotNull($lead->fresh()->dono_confirmado_em);
        $this->assertTrue(Conversation::where('telefone_e164', self::OWNER)->sole()->botMayReply());
    }

    public function test_wrong_number_is_scoped_to_the_company_and_does_not_send_confirmation(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra empresa']);
        $otherLead = Lead::create(['empresa_id' => $other->id, 'nome' => 'Carla', 'telefone' => self::COMPANY, 'source' => 'manual']);
        $otherConversation = Conversation::create(['empresa_id' => $other->id, 'lead_id' => $otherLead->id, 'telefone' => self::COMPANY, 'status' => 'active']);

        $this->receive(self::COMPANY, 'Número errado.', 'João');

        Http::assertNothingSent();
        $this->assertTrue($otherConversation->fresh()->botMayReply());
        $this->assertFalse($otherLead->fresh()->isOptedOut());
        $this->assertFalse($this->lead->fresh()->isOptedOut());
    }

    public function test_correcting_wrong_number_phrase_does_not_block_the_contact(): void
    {
        $this->receive(self::COMPANY, 'Não é número errado. Sou a Carla, pode falar.', 'Carla Souza');

        $this->assertSame('active', Conversation::where('telefone_e164', self::COMPANY)->sole()->status);
        $this->assertNotNull($this->lead->fresh()->dono_confirmado_em);
    }

    public function test_spanish_wrong_number_blocks_automation(): void
    {
        $this->receive(self::COMPANY, 'Número equivocado, no conozco a Carla.', 'Juan');

        $this->assertFalse(Conversation::where('telefone_e164', self::COMPANY)->sole()->botMayReply());
        $this->assertSame(0, $this->lead->fresh()->contact_confidence);
    }

    #[DataProvider('numbersThatAreNotTheOwners')]
    public function test_a_number_said_to_be_someone_elses_is_not_a_referral(string $text): void
    {
        $this->receive(self::COMPANY, $text, 'Studio Bella');

        $this->assertSame(self::COMPANY, $this->lead->fresh()->telefone_e164);
        $this->assertSame(1, $this->lead->contacts()->count());
        $this->assertSame(0, OutreachDraft::where('indicacao', true)->count());
    }

    public static function numbersThatAreNotTheOwners(): array
    {
        return [
            ['o delivery é no 47 99691-8841'], ['quem vê isso é o contador, 47 99691-8841'],
            ['não é aqui, o entregador é 47 99691-8841'], ['nosso fixo é 47 3222-1111'],
            ['suporte do nosso sistema é 47 99691-8841'], ['não temos interesse, qualquer coisa 47 99691-8841'],
            ['47 99691-8841 é o do delivery'], ['o whats da loja é 47 99691-8841'],
        ];
    }

    #[DataProvider('numbersThatMayBeTheOwners')]
    public function test_a_number_pointed_to_is_still_a_referral(string $text): void
    {
        $this->receive(self::COMPANY, $text, 'Studio Bella');

        $this->assertSame(self::OWNER, $this->lead->fresh()->telefone_e164);
    }

    public static function numbersThatMayBeTheOwners(): array
    {
        return [
            ['47 99691-8841'], ['fala com a Carla, ela cuida dos pedidos: 47 99691-8841'],
            ['o dono da loja é 47 99691-8841'], ['quem cuida do delivery é a Maria, 47 99691-8841'],
            ['47 99691-8841, é do dono'], ['o delivery é 47 3222-1111, a dona é 47 99691-8841'],
        ];
    }

    public function test_who_said_to_be_the_owner_passes_a_number_on_only_by_pointing_at_somebody(): void
    {
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'telefone' => self::COMPANY,
            'status' => 'active', 'whatsapp_channel_id' => $this->channel->id, 'papel_declarado' => 'dono',
        ]);

        $this->receive(self::COMPANY, 'os clientes chamam no 47 99691-8841', 'Studio Bella');
        $this->assertSame(1, $this->lead->contacts()->count());

        $this->receive(self::COMPANY, 'quem cuida disso é minha sócia, 47 99691-8841', 'Studio Bella');
        $this->assertSame(self::OWNER, $this->lead->fresh()->telefone_e164);
        $this->assertSame('dono', $conversation->fresh()->papel_declarado);
    }

    public function test_a_hidden_number_passes_the_owners_contact_on_and_counts_as_a_reply(): void
    {
        $sequence = app(\App\Services\Prospecting\FollowUpCadence::class)->sequenceFor($this->empresa);
        $enrollment = SequenceEnrollment::create([
            'sequence_id' => $sequence->id, 'lead_id' => $this->lead->id, 'status' => 'active', 'next_send_at' => now(),
        ]);
        // Another lead's number-less contact must never be taken for the hidden one.
        Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'telefone' => 'lid:201843727138927',
            'status' => 'active', 'whatsapp_channel_id' => $this->channel->id,
        ]);

        $this->receive('lid:201843727138927', 'Fala com a Carla: 47 99691-8841', 'Studio Bella');

        $lead = $this->lead->fresh();
        $this->assertSame([self::OWNER, 'respondeu'], [$lead->telefone_e164, $lead->status]);
        $this->assertSame('replied', $enrollment->fresh()->status);
    }

    private function receive(string $from, string $text, ?string $profileName): void
    {
        app(InboundMessageService::class)->store($this->channel, $from, $text, null, $profileName);
    }
}
