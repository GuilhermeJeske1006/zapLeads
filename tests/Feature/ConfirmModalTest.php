<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ConfirmModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_layout_mounts_global_confirmation_modal(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create(['user_id' => $user->id, 'nome' => 'Empresa Teste']);

        $this->actingAs($user)
            ->get(route('prospeccao.index'))
            ->assertOk()
            ->assertSee('role="alertdialog"', false)
            ->assertSee('id="app-confirm-title"', false)
            ->assertSee('x-on:app-confirm.window="handleRequest($event.detail)"', false);
    }

    public function test_no_blade_view_uses_native_browser_confirm_alert_or_prompt(): void
    {
        $offenders = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $contents = $file->getContents();
            if (preg_match('/\b(?:window\.)?(?:confirm|alert|prompt)\s*\(/', $contents)) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Blade views should use the global confirmation modal instead of native JS dialogs.');
    }

    public function test_admin_operations_forms_use_data_confirm_modal_attributes(): void
    {
        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $admin->forceFill(['is_master_admin' => true])->save();
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create(['user_id' => $owner->id, 'nome' => 'Tenant Operações']);

        $this->actingAs($admin)
            ->get(route('admin.operations.index'))
            ->assertOk()
            ->assertSee('data-confirm="', false)
            ->assertDontSee('onsubmit="return confirm(', false);
    }
}
