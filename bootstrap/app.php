<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Console\Scheduling\Schedule;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule
            ->command('prescription:reactivate-unfinished')
            ->dailyAt('07:00')
            ->timezone('Asia/Manila')
            ->withoutOverlapping();
        $schedule
            ->command('uddds:generate-daily')
            ->dailyAt('07:05')
            ->timezone('Asia/Manila')
            ->withoutOverlapping();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [\App\Http\Middleware\ApplyRolePreview::class]);
        $middleware->web(append: [\App\Http\Middleware\SubmissionScripts::class, \App\Http\Middleware\ProtectSubmissions::class]);
        $middleware->api(append: [\App\Http\Middleware\ProtectSubmissions::class]);
        $middleware->appendToPriorityList(\Illuminate\Auth\Middleware\Authorize::class, \App\Http\Middleware\ProtectSubmissions::class);
        $middleware->prependToPriorityList(\Illuminate\Auth\Middleware\Authorize::class, \App\Http\Middleware\ApplyRolePreview::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
