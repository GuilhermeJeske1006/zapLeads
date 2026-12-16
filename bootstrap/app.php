<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'set.locale' => \App\Http\Middleware\SetLocale::class,
            'onboarding' => \App\Http\Middleware\EnsureOnboardingComplete::class,
            'master.admin' => \App\Http\Middleware\EnsureMasterAdmin::class,
            'twilio.signature' => \App\Http\Middleware\ValidateTwilioSignature::class,
            'wuzapi.signature' => \App\Http\Middleware\ValidateWuzapiSignature::class,
            'domain.access' => \App\Http\Middleware\EnsureDomainAccess::class,
        ]);
        $middleware->web(prepend: [
            \App\Http\Middleware\ResolveDomain::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\SetTenantContext::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['anthropic_api_key']);
    })->create();
