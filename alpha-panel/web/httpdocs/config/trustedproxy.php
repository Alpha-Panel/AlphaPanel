<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The reverse proxies whose X-Forwarded-* headers are believed: addresses
    | or CIDR ranges, separated by commas. Empty means none, which is right as
    | long as browsers reach the panel directly on its own port.
    |
    | Whoever connects from an address listed here can state any client
    | address, and the login address filter, the address rules of API tokens,
    | the rate limits and the audit log all go by it. So list the proxy and
    | nothing more, never a whole private range: the hosted sites run on those.
    |
    */

    'proxies' => env('PANEL_TRUSTED_PROXIES') ?: null,

];
