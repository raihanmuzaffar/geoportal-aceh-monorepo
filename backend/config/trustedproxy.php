<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies
    |--------------------------------------------------------------------------
    |
    | Set TRUSTED_PROXIES explicitly at deployment cutover to the verified
    | comma-separated CIDR/IP list of edge TLS/Nginx reverse proxies (for
    | example, the internal Docker subnet or upstream edge proxy IP).
    | Never default to wildcard '*' or trust public forwarding headers directly.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
