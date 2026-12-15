<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\LeadContactOutcome;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\Prospecting\ContactRoleReader;
use App\Services\Prospecting\ReplyPlaybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Who answers a prospect: the profile name against the registry and the company, and what they say of themselves. */
class ContactRoleTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+5547996918841';

    private Empresa $empresa;
    private Lead $lead;
    private LeadContact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bot.typing_max_seconds' => 0]);
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'bot_ativo' => true]);
        WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7',
            'webhook_hmac_key' => str_repeat('k', 32), 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
        $this->lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria Bella Napoli Ltda', 'telefone' => self::PHONE, 'source' => 'internet',
            'status' => 'abordado', 'decisor_nome' => 'CARLA SOUZA DA SILVA', 'estrategia' => 'direto',
        ]);
        $this->contact = LeadContact::create([
            'lead_id' => $this->lead->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '(47) 99691-8841',
            'valor_e164' => self::PHONE, 'line_type' => 'mobile', 'origem' => 'google_places', 'origens' => ['google_places'],
            'tem_whatsapp' => true, 'confianca' => 80, 'is_primary' => true,
        ]);
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id, 'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi! Vocês marcam pedidos por aqui?']);
    }

    public function test_the_profile_name_tells_owner_company_unknown_or_nothing(): void
    {
        $this->assertSame(ContactRoleReader::DONO, $this->roleOf('Carla Souza'));
        $this->assertSame(ContactRoleReader::EMPRESA, $this->roleOf('Pizzaria Bella Napoli'));
        $this->assertSame(ContactRoleReader::EMPRESA, $this->roleOf('Pizzaria Bella Napoli Atendimento'));
        $this->assertSame(ContactRoleReader::DESCONHECIDO, $this->roleOf('Marcos'));
        $this->assertSame(ContactRoleReader::DESCONHECIDO, $this->roleOf('Carla Mendes'));
        $this->assertSame(ContactRoleReader::SEM_NOME, $this->roleOf(null));
    }

    public function test_a_business_accounts_verified_name_counts_as_the_company(): void
    {
        $this->contact->update(['business_name' => 'Napolitana Pizzas Artesanais']);

        $this->assertSame(ContactRoleReader::EMPRESA, $this->roleOf('Napolitana Pizzas Artesanais'));
    }

    public function test_a_confirmed_owner_stays_the_owner(): void
    {
        $this->contact->update(['dono_confirmado_em' => now()]);

        $this->assertSame(ContactRoleReader::DONO, $this->roleOf('Pizzaria Bella Napoli'));
    }

    public function test_the_company_profile_makes_the_bot_ask_even_when_the_number_was_scored_as_the_owners(): void
    {
        $playbook = ReplyPlaybook::for($this->conversation('Pizzaria Bella Napoli'));

        $this->assertSame('empresa', $playbook['papel']);
        $this->assertStringContainsString('QUEM_RESPONDEU: empresa', $playbook['system']);
        // The company number: the goal is the owner's contact, unless the person says they decide.
        $this->assertStringContainsString('Este número é da empresa', $playbook['system']);
        $this->assertStringContainsString('Exceção: se a própria pessoa disser', $playbook['system']);
    }

    public function test_the_owner_is_sold_to_even_when_the_number_was_scored_as_the_companys(): void
    {
        $this->lead->update(['estrategia' => 'pedir_indicacao']);

        $playbook = ReplyPlaybook::for($this->conversation('Carla Souza'));

        $this->assertSame('dono', $playbook['papel']);
        $this->assertStringContainsString('QUEM_RESPONDEU: dono', $playbook['system']);
        $this->assertStringNotContainsString('Este número é da empresa', $playbook['system']);
    }

    public function test_an_unknown_person_is_asked_who_decides_and_never_called_by_the_profile_name(): void
    {
        $playbook = ReplyPlaybook::for($this->conversation('Marcos'));

        $this->assertStringContainsString('QUEM_RESPONDEU: desconhecido', $playbook['system']);
        $this->assertStringContainsString('descubra com uma pergunta natural quem decide', $playbook['system']);
        $this->assertStringContainsString('Nunca chame a pessoa por esse nome', $playbook['system']);
        $this->assertStringNotContainsString('Este número é da empresa', $playbook['system']);
    }

    public function test_an_employee_who_says_so_turns_the_conversation_into_a_request_for_the_owner(): void
    {
        $conversation = $this->conversation('Marcos');

        $this->aiAnswers('funcionario');
        $this->respond($conversation, 'Sou o atendente, quem resolve isso é a patroa.');

        $conversation->refresh();
        $this->assertSame(['funcionario', 'funcionario'], [$conversation->papel_declarado, $conversation->papel_contato]);
        $this->assertStringContainsString('Este número é da empresa', ReplyPlaybook::for($conversation)['system']);
        // The number was the company's: recorded by source.
        $this->assertSame('empresa', LeadContactOutcome::where('origem', 'google_places')->value('resultado'));
    }

    public function test_a_contact_who_says_they_decide_is_the_owner_from_then_on(): void
    {
        $conversation = $this->conversation('Pizzaria Bella Napoli');

        $this->aiAnswers('dono');
        $this->respond($conversation, 'Sou eu mesmo que cuido disso, pode falar.');

        $conversation->refresh();
        $this->assertSame(['dono', 'dono'], [$conversation->papel_declarado, $conversation->papel_contato]);
        $this->assertStringNotContainsString('Este número é da empresa', ReplyPlaybook::for($conversation)['system']);
        $this->assertSame(0, LeadContactOutcome::count());
    }

    public function test_no_declaration_leaves_the_role_to_the_profile(): void
    {
        $conversation = $this->conversation('Pizzaria Bella Napoli');

        $this->aiAnswers(null);
        $this->respond($conversation, 'Oi, tudo bem?');

        $this->assertNull($conversation->fresh()->papel_declarado);
    }

    public function test_the_role_is_kept_on_the_conversation_when_a_message_arrives(): void
    {
        $conversation = $this->conversation('Pizzaria Bella Napoli');

        ContactRoleReader::refresh($conversation);

        $this->assertSame('empresa', $conversation->fresh()->papel_contato);
    }

    public function test_a_catalog_contact_has_no_role(): void
    {
        $this->lead->update(['source' => 'catalogo']);

        $this->assertNull(ContactRoleReader::refresh($this->conversation('Marcos')));
    }

    private function roleOf(?string $perfil): string
    {
        return ContactRoleReader::read($this->conversation($perfil), $this->lead->fresh());
    }

    private function conversation(?string $perfil): Conversation
    {
        return Conversation::updateOrCreate(
            ['empresa_id' => $this->empresa->id, 'telefone_e164' => self::PHONE],
            [
                'lead_id' => $this->lead->id, 'telefone' => self::PHONE, 'status' => 'active', 'perfil_nome' => $perfil,
                'whatsapp_channel_id' => $this->empresa->defaultChannel()->id, 'last_inbound_at' => now(),
                'papel_declarado' => null, 'papel_contato' => null,
            ],
        )->fresh();
    }

    private function respond(Conversation $conversation, string $text): void
    {
        $this->fakeWuzapi();
        $message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => $text, 'type' => 'text', 'status' => 'delivered']);

        app()->call([new AutoRespondJob($conversation, $text, $message->id), 'handle']);
    }

    private function aiAnswers(?string $declared): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'leitura' => '', 'mensagem' => 'Entendi! Com quem posso falar sobre isso?', 'etapa' => 'diagnostico',
            'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false, 'papel_declarado' => $declared,
        ]);
        $this->app->instance(AIService::class, $ai);
    }
}
