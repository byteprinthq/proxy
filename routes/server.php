<?php

use Illuminate\Support\Facades\Route;
use WebDomains\Language;
use WebDomains\ServerController;

// /api/client/servers/{server}/extensions/proxy. The panel lets every person of a server through: each action checks its own right.
Route::controller(ServerController::class)->middleware(Language::class)->whereNumber(['domain', 'other'])->group(function (): void {
    Route::get('/', 'index');
    Route::get('/{domain}/answers', 'answers')->middleware('throttle:60,1,proxy-answers');
    Route::post('/{domain}/check', 'check')->middleware('throttle:30,1,proxy-check');
    Route::middleware('throttle:20,1,proxy-write')->group(function (): void {
        Route::post('/', 'store');
        Route::patch('/{domain}', 'update');
        Route::delete('/{domain}', 'destroy');
        Route::put('/{domain}/below/{other}', 'allow');
    });
});
