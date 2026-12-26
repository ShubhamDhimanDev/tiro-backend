<?php

use App\Mcp\Servers\AdminServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Http\Middleware\CheckToken;

if (config('mcp.admin_enabled')) {
    // Discovery and self-registration are public by design (Claude calls them
    // before anyone has signed in), so they are throttled.
    Route::middleware('throttle:30,1')->group(function (): void {
        Mcp::oauthRoutes();
    });

    Mcp::web('/mcp/admin', AdminServer::class)
        ->middleware(['auth:api', CheckToken::using(Registrar::OAUTH_SCOPE), 'throttle:mcp-admin'])
        ->name('mcp.admin');
}
