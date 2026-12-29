<?php

use Illuminate\Support\Facades\Route;
use WebDomains\TunnelController;

// /extensions/proxy, open to everybody: a machine asks here for the script and, with a code that works once, for the key of its tunnel. No session, no cookies.
Route::withoutMiddleware('web')->middleware('throttle:20,1,proxy-tunnel')->controller(TunnelController::class)->group(function (): void {
    Route::get('/tunnel.sh', 'script');
    Route::post('/tunnel', 'key');
});
