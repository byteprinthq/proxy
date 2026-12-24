<?php

use Illuminate\Support\Facades\Route;
use WebDomains\AdminController;
use WebDomains\Language;

// /api/admin/extensions/proxy, administrators only.
Route::controller(AdminController::class)->middleware(Language::class)->whereNumber('domain')->group(function (): void {
    Route::get('/', 'index');
    Route::get('/nodes', 'nodes');
    Route::put('/rules', 'save');
    Route::get('/domains', 'domains');
    Route::post('/domains/{domain}/again', 'again');
    Route::delete('/domains/{domain}', 'destroy');
});
