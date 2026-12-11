<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublicCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_whatsapp_link_after_capture_carries_the_country_code(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        Empresa::create(['user_id' => $user->id, 'nome' => 'Loja', 'slug' => 'loja-x', 'whatsapp' => '(47) 9280-1006', 'ativo' => true]);

        $response = $this->postJson('/loja/loja-x/lead', ['nome' => 'Ana', 'telefone' => '(47) 90000-1234']);

        $response->assertOk();
        $this->assertStringStartsWith('https://wa.me/5547992801006?text=', $response->json('whatsapp_url'));
    }
}
