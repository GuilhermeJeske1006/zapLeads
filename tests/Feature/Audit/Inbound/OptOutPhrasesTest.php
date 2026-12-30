<?php

namespace Tests\Feature\Audit\Inbound;

use App\Services\AIService;
use App\Services\OptOutDetector;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Explicit requests to stop must be seen (classifier or command), whatever the wording. */
class OptOutPhrasesTest extends TestCase
{
    #[DataProvider('requests')]
    public function test_explicit_stop_request_is_detected(string $text): void
    {
        // A classifier that understands it: the detector only has to get the text to it.
        $this->app->instance(AIService::class, Mockery::mock(AIService::class, fn (MockInterface $ai) => $ai
            ->shouldReceive('classificarRespostaProspeccao')->andReturn('opt_out')));

        $this->assertNotNull(app(OptOutDetector::class)->kind($text), "Not detected: {$text}");
    }

    public static function requests(): array
    {
        $texts = [
            'me tira daí', 'tira meu contato', 'apaga meu contato', 'apague meu contato', 'exclua meu contato',
            'exclui meu contato', 'deleta meu número', 'retira meu número', 'esquece meu número', 'quero ser removido',
            'me tira da sua lista', 'não entre mais em contato', 'por favor não entre em contato novamente',
            'não me procure mais', 'n me chama mais', 'não me liguem', 'não perturbe', 'não me incomode',
            'me deixa em paz', 'para de encher o saco', 'isso é spam', 'vou bloquear', 'vou denunciar',
            'não autorizo o contato', 'não envie', 'nunca mais me mande', 'chega de propaganda', 'unsubscribe',
            'Para!', 'chega', 'sem propaganda por favor', 'paren',
            // es
            'no me manden más mensajes', 'no me contacten', 'no molestar', 'elimina mi número', 'borra mi número',
            'quítame de la lista', 'no escriban más', 'no me llamen',
        ];

        return array_combine($texts, array_map(fn ($t) => [$t], $texts));
    }
}
