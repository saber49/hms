<?php

function redirectToSharedLogin(string $portal, string $legacyPage): never
{
    $params = ['portal' => $portal];
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
    if (preg_match('~\A/([a-z0-9][a-z0-9_-]{0,99})/' . preg_quote($legacyPage, '~') . '\z~', $path, $match)) {
        $params['tenant_slug'] = $match[1];
    }

    header('Cache-Control: private, no-store');
    header('Location: /login.php?' . http_build_query($params), true, 303);
    exit;
}
