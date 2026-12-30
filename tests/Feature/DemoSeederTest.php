<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_a_usable_demo(): void
    {
        $this->seed();
        $this->seed();

        $admin = User::where('email', 'admin@catalogo.test')->firstOrFail();
        $this->actingAs($admin)->get('/')->assertOk();
        $this->assertDatabaseCount('leads', 4);
    }
}
