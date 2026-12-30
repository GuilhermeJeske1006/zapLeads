<?php

namespace Tests\Feature\Qa;

use App\Models\AutomationIncident;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Notifications\HandoffUnattended;
use App\Services\AIService;
use App\Services\Autopilot\AutopilotSupervisor;
use App\Services\Handoff\HandoffService;
use App\Services\InboundMessageService;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ProspectingPlaybook;
use App\Services\Prospecting\VeddiQuote;
use App\Services\Receita\RegistryName;
use App\Support\AutomaticReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Total price, stored CPFs, automatic replies, stalled work, unattended cases and Ana's wording. */
class ImprovementsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const PLAYBOOK = [
        'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
        'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
    ];

    /** A number with valid check digits, made up for the test. */
    private const CPF = '52998224725';

    private const AWAY = 'Olá! Agradecemos o contato. Nosso horário de atendimento é das 18h às 23h. Responderemos em breve.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->mock(AIService::class)->shouldIgnoreMissing();
        $this->app->setLocale('pt_BR');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 30)->setTime(10, 0)->utc());
    }

    public function test_the_monthly_total_is_added_up_when_it_matches_the_price_sheet(): void
    {
        $terms = 'Plano VEDDI: R$99/mês com 1 filial; R$79/mês por filial adicional. Ativação única de R$99 junto à primeira mensalidade. Adicionais por filial/mês: PDV R$99; Garçom R$99 (exige PDV); Fiscal R$149;';
        $empresa = $this->empresa(['contexto_comercial' => ['condicoes_comerciais' => $terms]]);
        $sheet = "- R\$99 por mês com 1 filial.\n- Filial a mais: R\$79 por mês cada.\n- PDV completo (PDV, mesas e caixa): R\$99/mês por filial.\n- Módulo Fiscal (NFC-e): R\$149/mês por filial.\n- Módulo Garçom: R\$99/mês por filial. Requer PDV.";
        $knowledge = app(KnowledgeService::class);
        $knowledge->ingest($knowledge->createBase($empresa, 'Vendas'), 'Preços', $sheet, meta: ['tipo' => 'preco', 'valido_ate' => '2027-03-31']);
        $this->assertNotEmpty(app(KnowledgeService::class)->validPrices($empresa));
        $quote = app(VeddiQuote::class);

        $this->assertStringContainsString('fica R$ 1.001 por mês', $quote->estimate($empresa, 'tenho 3 lojas, quero plano base, pdv e fiscal em todas. quanto pago por mes?'));
        $this->assertStringContainsString('R$ 1.298 por mês', $quote->estimate($empresa, 'quanto para 3 lojas com pdv, fiscal e garcom em todas'));
        $this->assertNull($quote->estimate($empresa, 'quanto para 3 lojas com garcom em todas'));
        // "Nas três" is all of them; another number there is not.
        $this->assertStringContainsString('R$ 1.001 por mês', $quote->estimate($empresa, 'tenho 3 lojas, quero plano base, pdv e fiscal nas tres, quanto fica por mes?'));
        $this->assertStringContainsString('R$ 1.001 por mês', $quote->estimate($empresa, 'tenho 3 lojas, quanto fica o pdv e fiscal nas 3 lojas'));
        $this->assertNull($quote->estimate($empresa, 'tenho 3 lojas, quanto fica o pdv nas 2'));

        // The sheet changed and the profile didn't: no total from the old price.
        $empresa->contexto_comercial = ['condicoes_comerciais' => str_replace('Fiscal R$149', 'Fiscal R$129', $terms)];
        $this->assertNull($quote->estimate($empresa, 'quanto para 3 lojas com pdv e fiscal em todas'));
    }

    public function test_stored_cpfs_are_removed_and_phones_are_kept(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, [
            'nome' => 'MARIA SILVA ' . self::CPF,
            'razao_social' => 'MARIA SILVA ' . self::CPF,
            'dossie' => ['outras_empresas' => [['nome' => 'MARIA SILVA ' . self::CPF, 'telefone' => '44991886565']]],
            'cnpj_candidatos' => [['razao_social' => 'MARIA SILVA ' . self::CPF, 'cnpj' => '12345678000195']],
        ]);
        $lead->contacts()->create(['empresa_id' => $empresa->id, 'tipo' => 'telefone', 'valor' => '44991886565', 'valor_e164' => '+5544991886565', 'origem' => 'cnpj_socio',
            'confianca' => 10, 'evidencia' => 'Receita: outra empresa (MARIA SILVA ' . self::CPF . ', CNPJ 12345678000195), telefone 44991886565']);

        $this->artisan('leads:remove-cpf', ['--dry-run' => true])->assertSuccessful();
        $this->assertStringContainsString(self::CPF, $lead->fresh()->nome);

        $this->artisan('leads:remove-cpf')->assertSuccessful();

        $lead->refresh();
        $this->assertSame(['MARIA SILVA', 'MARIA SILVA'], [$lead->nome, $lead->razao_social]);
        $this->assertSame('MARIA SILVA', $lead->dossie['outras_empresas'][0]['nome']);
        $this->assertSame('44991886565', $lead->dossie['outras_empresas'][0]['telefone']);
        $this->assertSame('MARIA SILVA', $lead->cnpj_candidatos[0]['razao_social']);
        $this->assertSame('Receita: outra empresa (MARIA SILVA, CNPJ 12345678000195), telefone 44991886565', $lead->contacts()->value('evidencia'));
        // An 11-digit run without valid check digits is not a CPF.
        $this->assertSame('Ligue 44991886565', RegistryName::withoutCpf('Ligue 44991886565'));
    }

    public function test_an_automatic_reply_does_not_end_the_follow_ups(): void
    {
        [$channel, $lead] = $this->prospect();

        $this->inbound($channel, $lead, self::AWAY);

        $this->assertSame('abordado', $lead->fresh()->status);
        $this->assertNull($lead->outreachAttempts()->latest('id')->first()->responded_at);
        $this->assertSame('active', SequenceEnrollment::where('lead_id', $lead->id)->value('status'));
        $this->assertSame(0, Message::where('sender', 'user')->count(), 'nothing is answered to an away notice');

        // A person then writes: now it is a reply.
        $this->inbound($channel, $lead, 'quem fala?');
        $this->assertSame('respondeu', $lead->fresh()->status);
        $this->assertNotSame('active', SequenceEnrollment::where('lead_id', $lead->id)->value('status'));
    }

    #[DataProvider('texts')]
    public function test_only_machine_texts_count_as_automatic(string $text, bool $automatic): void
    {
        $this->assertSame($automatic, AutomaticReply::is($text));
    }

    public static function texts(): array
    {
        return [
            [self::AWAY, true],
            ['Seja bem-vindo à Pizzaria do Zé! Como podemos ajudar?', true],
            ['Esta é uma mensagem automática. Retornaremos assim que possível.', true],
            ['Obrigado pelo contato! Em breve um de nossos atendentes responde.', true],
            ['Obrigado pelo contato, mas não temos interesse.', false],
            ['Obrigado pelo contato!', false],
            ['Agradecemos o contato, já temos sistema.', false],
            ['Qual o horário de atendimento de vocês?', false],
            ['Bem vindo! Quanto custa?', false],
            ['Oi, pode falar', false],
        ];
    }

    #[DataProvider('pilot')]
    public function test_a_lost_follow_up_and_a_lost_send_are_recovered(bool $autopilot): void
    {
        Queue::fake();
        [, $lead, $empresa] = $this->prospect(['piloto_ativo' => $autopilot]);
        SequenceEnrollment::where('lead_id', $lead->id)->update(['current_step' => 1, 'next_send_at' => now()->subHours(5)]);

        app(AutopilotSupervisor::class)->supervise($empresa);
        app(AutopilotSupervisor::class)->supervise($empresa);

        Queue::assertPushed(\App\Jobs\DraftFollowUpJob::class, fn ($job) => $job->step === 1 && $job->delay === null);
        // The other one is the step the send itself scheduled, days ahead.
        $this->assertCount(1, Queue::pushed(\App\Jobs\DraftFollowUpJob::class, fn ($job) => $job->delay === null));
    }

    public static function pilot(): array
    {
        return ['autopilot off' => [false], 'autopilot on' => [true]];
    }

    public function test_with_the_autopilot_off_an_old_approval_goes_back_to_the_user(): void
    {
        Queue::fake();
        [, $lead, $empresa] = $this->prospect();
        $make = fn (int $hours) => OutreachDraft::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'etapa' => 1,
            'status' => 'approved', 'texto_final' => 'Oi', 'scheduled_for' => now()->subHours($hours)]);
        [$late, $old] = [$make(2), $make(24 * 10)];

        app(AutopilotSupervisor::class)->supervise($empresa);

        Queue::assertPushed(\App\Jobs\SendOutreachDraftJob::class, 1);
        $this->assertSame('approved', $late->fresh()->status);
        $this->assertSame(['failed', 'stale_approval'], [$old->fresh()->status, $old->fresh()->erro]);
    }

    public function test_nothing_is_recovered_while_the_operation_is_paused(): void
    {
        Queue::fake();
        [, $lead, $empresa] = $this->prospect(['operacao_pausada_at' => now()]);
        SequenceEnrollment::where('lead_id', $lead->id)->update(['current_step' => 1, 'next_send_at' => now()->subHours(5)]);

        app(AutopilotSupervisor::class)->supervise($empresa);

        Queue::assertNotPushed(\App\Jobs\DraftFollowUpJob::class, fn ($job) => $job->delay === null);
        $this->assertSame(0, AutomationIncident::count());
    }

    public function test_an_unattended_case_is_also_told_by_email(): void
    {
        Notification::fake();
        [$channel, $lead, $empresa] = $this->prospect();
        $this->inbound($channel, $lead, 'consegue fazer um desconto pra mim?');
        $this->assertSame(1, HandoffCase::count());
        $this->assertFalse((bool) $empresa->notificar_dono_whatsapp);

        $this->travel(3)->hours();
        app(HandoffService::class)->escalateDue();
        app(HandoffService::class)->escalateDue();

        Notification::assertSentToTimes($empresa->user, HandoffUnattended::class, 1);
    }

    public function test_praise_for_a_competitor_and_stock_openers_are_dropped(): void
    {
        $playbook = ProspectingPlaybook::for($this->empresa(['playbook_prospeccao' => self::PLAYBOOK]));

        $this->assertSame('O que você mudaria nele hoje?', $playbook->polish('Beleza, o Saipos é uma boa escolha. O que você mudaria nele hoje?'));
        $this->assertSame('Como chegam os pedidos hoje?', $playbook->polish('Que bom ter você por aqui. Como chegam os pedidos hoje?'));
        // Kept: a price, the product itself, a question, and a message that would be left empty.
        foreach (['O plano é uma boa opção: R$99 por mês.', 'A Veddi é uma boa opção para isso.', 'O Saipos é uma boa escolha?', 'Ótima escolha!'] as $kept) {
            $this->assertSame($kept, $playbook->polish($kept));
        }
    }

    /** @return array{WhatsAppChannel, Lead, \App\Models\Empresa} */
    private function prospect(array $attributes = []): array
    {
        $empresa = $this->empresa($attributes + ['nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => self::PLAYBOOK]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa, ['estrategia' => 'direto']);
        $draft = OutreachDraft::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'whatsapp_channel_id' => $channel->id,
            'etapa' => 0, 'status' => 'draft']);
        app(OutreachService::class)->markAssisted($draft, 'Oi! Quem cuida dos pedidos aí?');

        return [$channel, $lead->fresh(), $empresa];
    }

    private function inbound(WhatsAppChannel $channel, Lead $lead, string $text): void
    {
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, $text, 'm-' . uniqid(), 'Rafa');
    }
}
