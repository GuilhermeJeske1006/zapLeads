<?php

namespace Tests\Feature\Qa;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Services\Prospecting\PlaybookConversation;
use App\Services\Prospecting\ProspectingPlaybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The deterministic rules of Veddi's playbook against everyday restaurant Portuguese. */
class HandoverRulesTest extends TestCase
{
    use RefreshDatabase;

    private function rules(string $text, array $state = []): ?array
    {
        return app(PlaybookConversation::class)->rules((new Conversation)->forceFill(['qualificacao' => $state]), $text);
    }

    private function violations(string $message, string $lastInbound = 'oi'): array
    {
        return ProspectingPlaybook::for((new Empresa)->forceFill(['playbook_prospeccao' => ['chave' => 'veddi']]))
            ->replyViolations($message, $lastInbound);
    }

    /** Leaving it for later or telling their own hours is not offering a time for the demo. */
    #[DataProvider('notATime')]
    public function test_after_asking_the_day_it_is_not_a_preference(string $text): void
    {
        $this->assertNull($this->rules($text, ['demo' => PlaybookConversation::DEMO_ASKED]));
    }

    public static function notATime(): array
    {
        return array_map(fn (string $text) => [$text], [
            'sexta não posso', 'to na correria hoje', 'hoje tá muito corrido', 'hoje foi complicado aqui', 'amanha te falo',
            'amanhã eu vejo e te retorno', 'semana que vem a gente vê', 'vou ver com meu socio amanha', 'a gente abre às 18h',
            'só abrimos a noite', 'atendemos de terça a domingo', 'Olá! Atendemos de segunda a sábado, das 18h às 23h.',
        ]);
    }

    #[DataProvider('times')]
    public function test_after_asking_the_day_a_time_is_still_a_preference(string $text): void
    {
        $this->assertSame('demonstracao', $this->rules($text, ['demo' => PlaybookConversation::DEMO_ASKED])['motivo'] ?? null);
    }

    public static function times(): array
    {
        return array_map(fn (string $text) => [$text], [
            'sexta não dá, pode ser segunda', 'manhã não, só à tarde', 'não sei, talvez quinta', 'quinta às 15h', 'pode ser na terça de manhã',
        ]);
    }

    /** Talk about their operation or a refusal must not pause the bot. */
    #[DataProvider('discoveryTalk')]
    public function test_restaurant_talk_is_left_to_the_ai(string $text): void
    {
        $this->assertNull($this->rules($text));
    }

    public static function discoveryTalk(): array
    {
        return array_map(fn (string $text) => [$text], [
            // discount
            'preciso de desconto automatico pra retirada', 'o garçom consegue dar desconto?', 'se der desconto no pix o sistema calcula?',
            'consegue negociar o valor do frete?', 'o entregador quer negociar o valor', 'não quero desconto, quero saber se funciona',
            'nao preciso de desconto',
            // demo
            'pode parar com essa historia de demo', 'quero ver o preço antes da demonstração', 'antes de ver a demonstração quero saber o preço',
            'demo nao', 'demonstração? não, obrigado', 'quero ver se tem demo gravada', 'vou ver a demonstração do concorrente',
            'fazer demonstração de que?', 'Olá, seja bem vindo! Para ver a demonstração do nosso cardápio clique no link',
            // seller
            'quero falar com o atendente do ifood', 'preciso falar com o consultor do sebrae', 'pode passar para o atendente o pedido?',
            // support
            'ja sou cliente e gostei muito, sem problema nenhum', 'quero virar cliente de voces mas tenho um problema com entrega',
        ]);
    }

    public function test_a_customer_writing_vcs_with_a_failure_goes_to_support(): void
    {
        foreach (['ja sou cliente de vcs e a impressora parou', 'a gente usa a veddi e o caixa travou'] as $text) {
            $this->assertSame('suporte', $this->rules($text)['motivo'] ?? null, $text);
        }
        $this->assertSame('vendedor', $this->rules('quero falar com o consultor da veddi')['motivo'] ?? null);
    }

    #[DataProvider('offeredOrConfirmed')]
    public function test_offering_or_confirming_a_time_is_refused(string $message): void
    {
        $this->assertContains('horario', $this->violations($message));
    }

    public static function offeredOrConfirmed(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Você prefere terça de manhã ou quarta à tarde?', 'Prefere amanhã às 10h?', 'Consegue amanhã às 15h?',
            'Ficou para quinta às 14h então.', 'Agendado! Sexta às 10h.', 'Perfeito, amanhã às 10h então.',
            'Anotado: quinta 14h, confirmado.', 'Deixei reservado sexta às 10h pra você.', 'Vamos fazer quarta às 16h?',
        ]);
    }

    #[DataProvider('harmless')]
    public function test_talk_about_times_is_not_refused(string $message): void
    {
        $this->assertNotContains('horario', $this->violations($message));
    }

    public static function harmless(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Qual dia e período ficam melhor pra você?', 'Prefere de manhã ou à tarde?', 'O vendedor confirma o dia e o horário com você.',
            'Anotei sua preferência: quinta à tarde. O vendedor vai confirmar.', 'O pedido agendado para sábado às 12h aparece no painel.',
            'Os clientes preferem pedir sexta à noite pelo WhatsApp?',
        ]);
    }

    public function test_a_greeting_question_does_not_count_as_a_second_question(): void
    {
        foreach (['Boa tarde! Tudo bem com vocês? Como funciona hoje?', 'Olá, tudo bem por aí? Como chegam os pedidos?',
            'Oi, tudo joia contigo? Quem cuida dos pedidos?'] as $message) {
            $this->assertSame([], $this->violations($message), $message);
        }
        $this->assertContains('multiple_questions', $this->violations('Tudo bem? É no balcão? Ou no WhatsApp?'));
    }

    public function test_ana_may_say_who_she_is_when_asked_in_other_words(): void
    {
        $again = 'Sou a Ana, assistente virtual da Veddi.';
        foreach (['qual seu nome?', 'de onde vc fala?', 'como conseguiu meu número?', 'com quem eu falo?', 'que empresa é essa?'] as $asked) {
            $this->assertSame([], $this->violations($again, $asked), $asked);
        }
        $this->assertContains('apresentacao_repetida', $this->violations($again, 'minha empresa usa papel'));
    }
}
