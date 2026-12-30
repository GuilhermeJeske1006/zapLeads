<?php

use App\Http\Controllers\AutopilotController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\LangController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProspectingController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Admin\CostsController as AdminCostsController;
use App\Http\Controllers\Admin\OperationsController as AdminOperationsController;
use App\Http\Controllers\TenantOperationsController;
use App\Http\Controllers\TenantSwitchController;
use App\Livewire\Onboarding\EmpresaStep;
use Illuminate\Support\Facades\Route;

// Language switcher
Route::get('/operations/health', \App\Http\Controllers\OperationHealthController::class)
    ->middleware('throttle:60,1')->name('operations.health');

Route::get('/lang/{locale}', [LangController::class, 'switch'])->name('lang.switch');

// Opt-in page: the contact authorizes being approached on WhatsApp (permission source "landing")
Route::get('/privacidade/{slug}', [\App\Http\Controllers\OptInController::class, 'privacy'])->name('privacy.show');
Route::get('/autorizar/{slug}', [\App\Http\Controllers\OptInController::class, 'show'])->name('optin.show');
Route::post('/autorizar/{slug}', [\App\Http\Controllers\OptInController::class, 'store'])
    ->middleware('throttle:10,1')->name('optin.store');

// Webhook (no CSRF, no auth — Twilio signature required)
Route::post('/webhook/twilio', [WebhookController::class, 'twilio'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->middleware('twilio.signature')
    ->name('webhook.twilio');

// WuzAPI: inbound messages, receipts and number link events (no CSRF, no auth — signed per instance)
Route::post('/webhook/wuzapi', [WebhookController::class, 'wuzapi'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->middleware('wuzapi.signature')
    ->name('webhook.wuzapi');

// Official Meta WhatsApp Cloud API (opt-in adapter, no CSRF, HMAC X-Hub-Signature-256 verified)
Route::get('/webhook/whatsapp-cloud', [WebhookController::class, 'whatsappCloudVerify'])
    ->name('webhook.whatsapp_cloud.verify');
Route::post('/webhook/whatsapp-cloud', [WebhookController::class, 'whatsappCloud'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->name('webhook.whatsapp_cloud');

// Breeze auth routes
require __DIR__ . '/auth.php';

// Onboarding: cadastro (guest)
Route::middleware('guest')->prefix('onboarding')->name('onboarding.')->group(function () {
    Route::get('/conta', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/conta', [RegisteredUserController::class, 'store'])->name('register.store');
});

// Onboarding (auth, sem middleware onboarding para evitar loop)
Route::middleware(['auth', 'set.locale'])->prefix('onboarding')->name('onboarding.')->group(function () {
    Route::get('/empresa', EmpresaStep::class)->name('empresa');
});

// Profile (Breeze)
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// Authenticated app routes (com middleware onboarding)
Route::middleware(['auth', 'set.locale', 'onboarding'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/empresa', [EmpresaController::class, 'edit'])->name('empresa.edit');
    Route::put('/empresa', [EmpresaController::class, 'update'])->name('empresa.update');


    Route::get('/chat', function (\Illuminate\Http\Request $request, \App\Services\Tenancy\TenantContext $tenants) {
        $user = $request->user();
        if (!($tenants->empresa() ?? $user?->resolvedEmpresa()) && $user?->isMasterAdmin()) {
            return redirect()->route('admin.operations.index');
        }

        return view('chat.index');
    })->name('chat.index');
    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::get('/prospeccao', [ProspectingController::class, 'index'])->name('prospeccao.index');
    Route::get('/piloto', [AutopilotController::class, 'index'])->name('piloto.index');
    Route::get('/atendimento/casos', fn () => view('handoff.index'))->name('handoff.index');
    Route::post('/tenant/switch', TenantSwitchController::class)->name('tenant.switch');

    Route::get('/operacoes', [TenantOperationsController::class, 'index'])->name('tenant.operations.index');
    Route::post('/operacoes/kill-switch', [TenantOperationsController::class, 'toggleKillSwitch'])->name('tenant.operations.kill-switch');

    Route::get('/plataforma', function (\Illuminate\Http\Request $request, \App\Services\Tenancy\TenantContext $tenants, \App\Services\Operations\RoleAccessService $access, TenantOperationsController $operations) {
        $user = $request->user();
        $empresa = $tenants->empresa() ?? $user?->resolvedEmpresa();
        if (!$empresa && $user?->isMasterAdmin()) {
            return redirect()->route('admin.operations.index');
        }
        abort_unless($empresa && $access->canOperateTenant($user, $empresa), 403);

        $requestedTab = $request->query('tab');

        $tab = in_array($requestedTab, ['conhecimento', 'membros', 'operacoes'], true)
            ? (string) $requestedTab
            : 'conhecimento';

        return view('platform.studio', [
            'empresa' => $empresa,
            'tab' => $tab,
            'operationsData' => $tab === 'operacoes' ? $operations->viewData($user, $empresa) : null,
            'superadminMode' => false,
            'userRole' => $user?->roleIn($empresa) ?? ($user?->isMasterAdmin() ? 'superadmin' : 'operator'),
            'canAdmin' => $access->canAdminTenant($user, $empresa),
        ]);
    })->name('platform.studio');

    Route::get('/simulador', function () {
        abort_unless(config('simulator.enabled'), 404);

        return view('simulador.index');
    })->name('simulador.index');
});

// Admin (superadmin / master admin only)
Route::middleware(['auth', 'set.locale', 'master.admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', fn () => redirect()->route('admin.operations.index'))->name('index');
    Route::get('/custos', [AdminCostsController::class, 'index'])->name('costs.index');
    Route::get('/custos/exportar', [AdminCostsController::class, 'exportCsv'])->name('costs.export');
    Route::get('/operacoes', [AdminOperationsController::class, 'index'])->name('operations.index');
    Route::post('/operacoes/kill-switch', [AdminOperationsController::class, 'toggleKillSwitch'])->name('operations.kill-switch');
    Route::post('/operacoes/fila/recuperar', [AdminOperationsController::class, 'recoverQueue'])->name('operations.queue-recover');
    Route::post('/operacoes/quotas', [AdminOperationsController::class, 'updateQuota'])->name('operations.quotas.update');
    Route::get('/empresas', [AdminOperationsController::class, 'tenants'])->name('tenants.index');
    Route::put('/empresas/{empresa}', [EmpresaController::class, 'updateFromAdmin'])->name('tenants.update');
    Route::post('/empresas/{empresa}/status', [AdminOperationsController::class, 'toggleTenantActive'])->name('tenants.status');
    Route::delete('/empresas/{empresa}', [AdminOperationsController::class, 'destroyTenant'])->name('tenants.destroy');
    Route::get('/empresas/{empresa}/plataforma', [AdminOperationsController::class, 'tenantStudio'])->name('tenants.studio');
});
