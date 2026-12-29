<?php

use Illuminate\Support\Facades\Route;
use WebDomains\AdminController;
use WebDomains\Language;
use WebDomains\TunnelController;

// /api/admin/extensions/proxy, administrators only.
Route::controller(AdminController::class)->middleware(Language::class)->whereNumber('domain')->group(function (): void {
    Route::get('/', 'index');
    Route::get('/nodes', 'nodes');
    Route::put('/rules', 'save');
    Route::get('/domains', 'domains');
    Route::post('/domains/{domain}/again', 'again');
    Route::delete('/domains/{domain}', 'destroy');
});

Route::controller(TunnelController::class)->middleware(Language::class)->prefix('tunnel')->group(function (): void {
    Route::get('/', 'index');
    Route::put('/', 'connect')->middleware('throttle:10,1,proxy-connect');
    Route::delete('/', 'disconnect');
    Route::post('/nodes/{node:id}', 'make')->whereNumber('node');
    Route::delete('/nodes/{node:id}', 'remove')->whereNumber('node');
});
