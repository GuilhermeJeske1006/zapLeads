<?php

namespace Tests\Feature\Audit\Inbound;

use App\Support\AutomaticReply;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AutomaticReplyPhrasesTest extends TestCase
{
    #[DataProvider('machines')]
    public function test_business_auto_message_is_not_a_reply(string $text): void
    {
        $this->assertTrue(AutomaticReply::is($text), "Read as a person: {$text}");
    }

    public static function machines(): array
    {
        return self::cases([
            "Oi! Bem-vindo(a) ao Burger House! 🍔 Confira nosso cardápio: https://cardapio.example/burger",
            "Olá, sou o assistente virtual da Pizzaria X. Escolha uma opção:\n1️⃣ Fazer pedido\n2️⃣ Falar com atendente",
            "Olá! Para fazer seu pedido acesse o link https://pedido.example/x",
            "Faça seu pedido pelo nosso cardápio digital: https://pedido.example/x",
            "Estamos fechados no momento. Nosso atendimento é das 18h às 23h.",
            "No momento estamos fora do horário de atendimento. Retornamos às 18h!",
            "Thanks for your message. We're unavailable right now, but will respond as soon as possible.",
            "Obrigado por entrar em contato! Em instantes um atendente irá falar com você.",
            "Obrigado por entrar em contato com Pizzaria X. Como podemos ajudar?",
            "Digite o número da opção desejada:\n1 - Cardápio\n2 - Horários",
            "Sua mensagem foi recebida! Logo te respondemos.",
            "Gracias por comunicarte con Pizzería X. ¿Cómo podemos ayudarte?",
            "Gracias por tu mensaje. No estamos disponibles en este momento.",
            "¡Hola! Bienvenido a Pizzería X. Elige una opción:\n1) Menú\n2) Pedidos",
        ]);
    }

    #[DataProvider('people')]
    public function test_a_person_answering_is_not_an_auto_message(string $text): void
    {
        $this->assertFalse(AutomaticReply::is($text), "Read as a machine: {$text}");
    }

    public static function people(): array
    {
        return self::cases([
            'Agradecemos o contato, porém no momento não.',
            'Agradecemos o contato, mas não vamos trocar de sistema.',
            'agradecemos o contato, vou passar pro dono',
            'bem vinda à loja, pode falar',
            'Seja bem-vindo a ligar quando quiser',
        ]);
    }

    private static function cases(array $texts): array
    {
        return array_combine($texts, array_map(fn ($t) => [$t], $texts));
    }
}
