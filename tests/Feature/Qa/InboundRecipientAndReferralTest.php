<?php

namespace Tests\Feature\Qa;

use App\Jobs\AutoRespondJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\ContactIdentityService;
use App\Services\Prospecting\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What a restaurant's front desk writes: a correction, an automatic greeting, our own number quoted back. */
class InboundRecipientAndReferralTest extends TestCase
{
    use RefreshDatabase;

    private const FRONT_DESK = '+5544999998888';
    private const SELLER = '+5544991886565';
    private const SUPPORT = '+5544920073195';

    private Lead $lead;
    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([GenerateOutreachDraftJob::class, AutoRespondJob::class]);
        $this->fakeWuzapi(['wuzapi.test/user/check' => fn (Request $request) => Http::response(['code' => 200, 'success' => true, 'data' => [
            'Users' => array_map(fn (string $phone) => ['IsInWhatsapp' => true, 'JID' => "{$phone}@s.whatsapp.net", 'Query' => $phone, 'VerifiedName' => ''], $request['Phone']),
        ]])]);

        $empresa = Empresa::create([
            'user_id' => User::factory()->create()->id, 'nome' => 'Veddi',
            'playbook_prospeccao' => ['chave' => 'veddi', 'vendas_telefone' => self::SELLER, 'suporte_telefone' => self::SUPPORT],
        ]);
        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => '9', 'provider_token' => 'token-9',
            'nome' => 'Vendas', 'numero' => '+5544900000001', 'is_default' => true, 'ativo' => true, 'status' => 'ready',
        ]);
        $this->lead = Lead::create([
            'empresa_id' => $empresa->id, 'nome' => 'Cantina da Nona', 'telefone' => self::FRONT_DESK, 'source' => 'internet',
            'status' => 'respondeu', 'decisor_nome' => 'JOAO DA SILVA', 'estrategia' => 'pedir_indicacao',
        ]);
        LeadContact::create([
            'lead_id' => $this->lead->id, 'empresa_id' => $empresa->id, 'tipo' => 'whatsapp', 'valor' => self::FRONT_DESK,
            'valor_e164' => self::FRONT_DESK, 'line_type' => 'mobile', 'origem' => 'overture', 'origens' => ['overture'],
            'tem_whatsapp' => true, 'confianca' => 40, 'is_primary' => true,
        ]);
        $this->conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'lead_id' => $this->lead->id, 'telefone' => self::FRONT_DESK,
            'status' => 'active', 'whatsapp_channel_id' => $channel->id, 'last_inbound_at' => now(),
        ]);
    }

    #[DataProvider('notAWrongNumber')]
    public function test_the_front_desk_is_not_taken_for_a_wrong_number(string $text): void
    {
        $this->assertFalse(app(ContactIdentityService::class)->rejectWrongRecipient($this->inbound($text)));
        $this->assertSame('active', $this->conversation->fresh()->status);
    }

    public static function notAWrongNumber(): array
    {
        return [
            ['não sou o João, sou a atendente'],
            ['nao sou o joao, ele nao ta agora'],
            ['Não sou o João não, vou passar pra ele'],
            ['não sou o João, aqui é a Maria do caixa'],
            ['passei o número errado, o certo é 44 99912-3456'],
        ];
    }

    #[DataProvider('wrongNumber')]
    public function test_a_wrong_number_still_stops_the_automation(string $text): void
    {
        $this->assertTrue(app(ContactIdentityService::class)->rejectWrongRecipient($this->inbound($text)));
        $this->assertSame('blocked', $this->conversation->fresh()->status);
    }

    public static function wrongNumber(): array
    {
        return [['não sou o João'], ['numero errado'], ['nao sou essa pessoa, ta enganado']];
    }

    #[DataProvider('notAReferral')]
    public function test_numbers_that_are_not_the_owners_are_not_taken_as_a_referral(string $text): void
    {
        app(ReferralService::class)->learnFrom($this->inbound($text));

        $this->assertSame([self::FRONT_DESK], $this->lead->contacts()->pluck('valor_e164')->all());
        Queue::assertNotPushed(GenerateOutreachDraftJob::class);
    }

    public static function notAReferral(): array
    {
        return [
            'saudação automática' => ['Olá! Bem-vindo à Cantina da Nona. Faça seu pedido pelo (44) 99777-1111 ou pelo nosso cardápio online.'],
            'ausência automática' => ['Agradecemos seu contato! Nosso horário de atendimento é das 18h às 23h. Delivery: 44 99777-1111'],
            'vendedor da Veddi citado' => ['chamei no 44 99188-6565 e ninguém respondeu'],
            'suporte da Veddi citado' => ['esse (44) 92007-3195 é de vocês?'],
        ];
    }

    public function test_a_number_we_wrote_ourselves_is_not_a_referral(): void
    {
        $this->conversation->messages()->create(['sender' => 'user', 'message' => 'Fale com nosso time no 44 99111-2222', 'type' => 'text', 'status' => 'sent']);

        app(ReferralService::class)->learnFrom($this->inbound('44 99111-2222 é esse?'));

        $this->assertSame([self::FRONT_DESK], $this->lead->contacts()->pluck('valor_e164')->all());
    }

    #[DataProvider('referrals')]
    public function test_the_owners_number_is_still_read(string $text): void
    {
        app(ReferralService::class)->learnFrom($this->inbound($text));

        $this->assertContains('+5544999123456', $this->lead->contacts()->pluck('valor_e164')->all());
    }

    public static function referrals(): array
    {
        return [
            ['manda pro 44 9 9912-3456'],
            ['Obrigado pelo contato! Quem resolve é o dono, chama no 99912-3456'],
        ];
    }

    private function inbound(string $text): Message
    {
        return $this->conversation->messages()->create(['sender' => 'lead', 'message' => $text, 'type' => 'text', 'status' => 'delivered']);
    }
}
