<?php

namespace Tests\Feature;

use App\Services\AIService;
use App\Services\OptOutDetector;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OptOutTest extends TestCase
{
    public function test_request_to_be_removed_from_the_list_is_an_opt_out(): void
    {
        $this->classifierAnswers('opt_out', times: 1);

        $this->assertTrue($this->detector()->isOptOut('Por favor me remove dessa lista'));
    }

    public function test_interest_is_not_an_opt_out(): void
    {
        $this->classifierAnswers(null, times: 0);

        $this->assertFalse($this->detector()->isOptOut('Parece interessante, me manda mais'));
    }

    #[DataProvider('bareCommands')]
    public function test_bare_command_needs_no_classifier(string $text): void
    {
        $this->classifierAnswers(null, times: 0);

        $this->assertTrue($this->detector()->isOptOut($text));
    }

    public static function bareCommands(): array
    {
        return [['Sair'], ['PARE!'], ['Não quero'], ['pode parar'], ['STOP']];
    }

    #[DataProvider('requestsToStop')]
    public function test_plural_and_spanish_requests_are_seen(string $text): void
    {
        $this->classifierAnswers('opt_out', times: 1);

        $this->assertTrue($this->detector()->isOptOut($text));
    }

    public static function requestsToStop(): array
    {
        return [
            ['Parem de me mandar mensagem'], ['Para de mandar mensagem pra cá'], ['Me tira da lista, por favor'],
            ['Dejen de enviarme mensajes'], ['No me escriban más, gracias'],
        ];
    }

    #[DataProvider('hurriedRequests')]
    public function test_a_hurried_request_to_stop_is_seen(string $text): void
    {
        // The classifier failing must not let any of them through.
        $this->app->instance(AIService::class, Mockery::mock(AIService::class, fn (MockInterface $ai) => $ai
            ->shouldReceive('classificarRespostaProspeccao')->andReturn(null)));

        $this->assertSame(OptOutDetector::STOP_ALL, $this->detector()->kind($text));
    }

    public static function hurriedRequests(): array
    {
        return [
            ['para de manda msg aqui por favor'], ['nao me manda msg'], ['Não me manda mensagem por favor'],
            ['não mande mensagem'], ['n manda mais msg'], ['para com isso'], ['chega de mensagem'],
            ['pare de envia mensagem aqui'], ['nao envia msg pra mim'],
        ];
    }

    #[DataProvider('talkThatIsNotARequest')]
    public function test_talk_about_orders_and_messages_needs_no_classifier(string $text): void
    {
        $this->classifierAnswers(null, times: 0);

        $this->assertFalse($this->detector()->isOptOut($text));
    }

    public static function talkThatIsNotARequest(): array
    {
        return [['A gente não manda cardápio'], ['Chega muita mensagem no pico'], ['para o balcão a gente manda a comanda']];
    }

    #[DataProvider('wordsContainingTerms')]
    public function test_terms_only_match_whole_words(string $text): void
    {
        $this->classifierAnswers(null, times: 0);

        $this->assertFalse($this->detector()->isOptOut($text));
    }

    public static function wordsContainingTerms(): array
    {
        return [['Vou preparar o orçamento e te falo'], ['Eu sairia mais cedo hoje'], ['Parece bom']];
    }

    public function test_classifier_decides_longer_messages(): void
    {
        $this->classifierAnswers('interest', times: 1);

        $this->assertFalse($this->detector()->isOptOut('Não quero perder essa promoção, me conta mais'));
    }

    public function test_opt_out_is_honoured_when_the_classifier_fails(): void
    {
        $this->classifierAnswers(null, times: 1);

        $this->assertTrue($this->detector()->isOptOut('Pare de me mandar mensagem por favor'));
    }

    public function test_cancelling_a_subscription_is_left_to_the_classifier(): void
    {
        $this->classifierAnswers('other', times: 1);

        $this->assertFalse($this->detector()->isOptOut('Cancelar assinatura'));
    }

    public function test_kinds_separate_no_interest_from_stop_everything(): void
    {
        $this->assertSame(OptOutDetector::STOP_MARKETING, $this->detector()->kind('Não tenho interesse'));
        $this->assertSame(OptOutDetector::STOP_MARKETING, $this->detector()->kind('não quero'));
        $this->assertSame(OptOutDetector::STOP_ALL, $this->detector()->kind('SAIR'));
        $this->assertSame(OptOutDetector::STOP_ALL, $this->detector()->kind('não me mande'));
        $this->assertNull($this->detector()->kind('quero sim'));
    }

    private function classifierAnswers(?string $intent, int $times): void
    {
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai
            ->shouldReceive('classificarRespostaProspeccao')
            ->times($times)
            ->andReturn($intent));
    }

    private function detector(): OptOutDetector
    {
        return app(OptOutDetector::class);
    }
}
