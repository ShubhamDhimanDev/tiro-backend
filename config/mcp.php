<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin server
    |--------------------------------------------------------------------------
    |
    | The Claude connector for the admin panel (routes/ai.php). Set this to
    | false to switch the connector off for everyone: its endpoint and its
    | sign-in routes are then not registered at all.
    |
    */

    'admin_enabled' => (bool) env('MCP_ADMIN_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Where a client that registers itself may send a signed-in staff member
    | back to. Only Claude's own domains, plus loopback for Claude Code.
    |
    */

    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'http://localhost',
    ],

    'custom_schemes' => [],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | The OAuth issuer. Null means this application's own URL.
    |
    */

    'authorization_server' => null,

];
