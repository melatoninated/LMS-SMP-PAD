<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => App\Http\Middleware\EnsureRole::class,
            'force.password' => App\Http\Middleware\ForcePasswordChange::class,
            'semester' => App\Http\Middleware\ApplySemesterContext::class,
            'semester.write' => App\Http\Middleware\EnsureActiveSemesterForWrites::class,
        ]);
        $middleware->api(append: [
            App\Http\Middleware\RecordApiActivity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
