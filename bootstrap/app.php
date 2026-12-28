<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\SetLocaleMiddleware::class,
            \App\Http\Middleware\EnforceTenantSessionTimeout::class,
        ]);
        $middleware->encryptCookies(except: [
            'theme',
            'locale',
            'sidebar',
        ]);
        $middleware->trimStrings(except: [
            'qr_template_fields.*.value',
            'qr_template_fields.*.default_value',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
