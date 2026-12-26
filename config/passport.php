<?php

use App\Http\Middleware\VisitOutsideInertia;

return [

    /*
    |--------------------------------------------------------------------------
    | Passport
    |--------------------------------------------------------------------------
    |
    | Passport only serves the Claude connector (routes/ai.php). Staff approve
    | it with their normal panel login, so it uses the `web` guard.
    |
    */

    'guard' => 'web',

    'middleware' => [VisitOutsideInertia::class],

    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'connection' => env('PASSPORT_CONNECTION'),

];
