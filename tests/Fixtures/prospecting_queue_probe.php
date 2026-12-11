<?php

// Isolated integration fixture. Never reads .env or connects to a real messaging provider.
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Jobs\RecordWorkerHeartbeat;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\LeadMessenger;
use App\Services\Prospecting\ContactPermissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

[$script, $mode, $database] = $argv;
if (!in_array($mode, ['setup', 'work', 'report'], true)
    || dirname($database) !== realpath(sys_get_temp_dir())
    || !str_starts_with(basename($database), 'zapleads-queue-probe-')) {
    throw new RuntimeException('An isolated temporary database is required.');
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
config([
    'app.env' => 'testing', 'app.key' => 'base64:'.base64_encode(str_repeat('q', 32)),
    'database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => $database,
    'database.connections.sqlite.busy_timeout' => 10000,
    'queue.default' => 'database', 'queue.connections.database.connection' => 'sqlite',
    'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => 'sqlite',
    'cache.default' => 'database', 'cache.stores.database.connection' => 'sqlite',
    'cache.stores.database.lock_connection' => 'sqlite',
    'mail.default' => 'array', 'broadcasting.default' => 'null',
    'services.anthropic.key' => null, 'services.wuzapi.base_url' => 'http://wuzapi.test',
    'logging.default' => 'single', 'logging.channels.single.path' => $database.'.log',
]);
DB::purge('sqlite');
Http::preventStrayRequests();
Http::fake(function ($request) {
    if (!str_ends_with($request->url(), '/chat/send/text')) {
        throw new RuntimeException('Unexpected request in queue probe.');
    }
    DB::table('probe_deliveries')->insert(['provider_id' => $request['Id'] ?? $request['ID'] ?? 'accepted']);
    usleep(150000);

    return Http::response(['success' => true, 'data' => ['Id' => $request['Id'] ?? 'probe', 'Timestamp' => 1]], 200);
});

if ($mode === 'setup') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Schema::create('probe_deliveries', function (Blueprint $table) {
        $table->id();
        $table->string('provider_id');
    });
    $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Fila isolada']);
    WhatsAppChannel::create(['empresa_id' => $empresa->id, 'provider' => 'wuzapi',
        'provider_account_id' => 'probe', 'provider_token' => 'fake', 'nome' => 'Teste',
        'numero' => '+5547999990000', 'is_default' => true, 'ativo' => true]);
    foreach (['+5547999991111', '+5547999992222'] as $index => $phone) {
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Contato fictício', 'telefone' => $phone, 'source' => 'internet']);
        app(ContactPermissionService::class)->grant($empresa, $phone, 'form', 'Autorização fictícia exclusiva da prova de fila.');
        app(LeadMessenger::class)->send($lead, 'Mensagem de teste isolado.');
        if ($index === 0) {
            SendWhatsAppMessageJob::dispatch(Message::latest('id')->first());
        } else {
            app(ContactPermissionService::class)->revoke($empresa->id, $phone);
        }
    }
    RecordWorkerHeartbeat::dispatch('default');
    RecordWorkerHeartbeat::dispatch('enrichment')->onQueue('enrichment');
    echo json_encode(['queued' => DB::table('jobs')->count()]);
} elseif ($mode === 'work') {
    exit(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default,enrichment',
        '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--timeout' => 15]));
} else {
    if (DB::table('probe_deliveries')->count() !== 1) {
        fwrite(STDERR, json_encode(['failures' => DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok($e, "\n"))->all(), 'messages' => Message::get(['status', 'error_code'])->toArray()], JSON_THROW_ON_ERROR));
        if (is_file($database.'.log')) {
            fwrite(STDERR, implode('', array_slice(file($database.'.log'), -5)));
        }
    }
    echo json_encode([
        'deliveries' => DB::table('probe_deliveries')->count(),
        'delivered' => Message::whereIn('status', ['sent', 'delivered'])->count(),
        'blocked' => Message::where('status', 'failed')->where('error_code', 'permission_required')->count(),
        'pending' => DB::table('jobs')->count(),
        'heartbeats' => DB::table('automation_heartbeats')->whereIn('name', ['worker:default', 'worker:enrichment'])->count(),
    ], JSON_THROW_ON_ERROR);
}
