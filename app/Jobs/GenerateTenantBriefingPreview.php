<?php

namespace App\Jobs;

use App\Services\Admin\AiAutoSetupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class GenerateTenantBriefingPreview implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const ERROR = 'Não foi possível gerar a prévia. Seu briefing foi mantido. Tente novamente.';

    public const REVISION_ERROR = 'Não foi possível aplicar os ajustes. A prévia anterior foi mantida. Tente novamente.';

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $cacheKey) {}

    public function handle(AiAutoSetupService $setup): void
    {
        $request = Cache::get($this->cacheKey);
        if ($request === null) {
            Log::notice('Tenant preview input missing. Check queue delay and shared cache configuration.', [
                'store' => config('cache.default'),
                'prefix' => config('cache.prefix'),
            ]);
            return;
        }
        if (($request['status'] ?? null) !== 'queued') {
            return;
        }
        Cache::put($this->cacheKey, ['status' => 'processing'], now()->addMinutes(4));

        try {
            $input = isset($request['input'])
                ? Crypt::decrypt($request['input'])
                : ['briefing' => Crypt::decryptString($request['briefing'])];
            $plan = isset($input['instructions'])
                ? $setup->reviseTenantPlan($input['plan'], $input['instructions'])
                : $setup->planTenantFromBriefing($input['briefing']);
            $result = ['status' => 'ready', 'plan' => Crypt::encrypt($plan)];
        } catch (InvalidArgumentException $e) {
            $result = ['status' => 'failed', 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);
            $result = ['status' => 'failed'];
        }

        Cache::put($this->cacheKey, $result, now()->addMinutes(15));
    }

    public function failed(): void
    {
        if (Cache::has($this->cacheKey)) {
            Cache::put($this->cacheKey, ['status' => 'failed'], now()->addMinutes(15));
        }
    }
}
