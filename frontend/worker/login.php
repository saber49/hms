<?php

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
$workerLogin = true;
require dirname(__DIR__) . '/login.php';
