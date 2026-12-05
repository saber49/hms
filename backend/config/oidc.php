<?php

return [
    'enabled' => env('OIDC_WEB_ENABLED', false),
    'issuer' => env('OIDC_ISSUER'),
    'client_id' => env('OIDC_CLIENT_ID'),
    'client_secret' => env('OIDC_CLIENT_SECRET'),
    'token_auth' => env('OIDC_TOKEN_AUTH', 'client_secret_basic'),
    'redirect_uri' => env('OIDC_REDIRECT_URI'),
    'office_acr' => env('OIDC_OFFICE_ACR'),
];
