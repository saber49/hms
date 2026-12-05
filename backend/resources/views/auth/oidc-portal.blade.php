<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Anmelden - Clood-X</title>
    <link rel="stylesheet" href="/assets/css/roboto.css?v=20261119ms1">
    <link rel="stylesheet" href="/assets/css/md3-tokens.css">
    <link rel="stylesheet" href="/assets/css/auth-md3.css?v=20261116ui1">
    <script src="/assets/js/oidc-portal-session.js?v=20261205oidc1" defer></script>
</head>
<body>
    <main class="login-container">
        <header class="login-logo"><h1>Clood-X</h1><p>Operations Management System</p></header>
        <section class="login-card">
            <h2>{{ count($choices) > 1 ? 'Zugang auswählen' : 'Anmelden' }}</h2>
            <p id="ssoMessage" role="status"></p>
            <form id="ssoChoice" action="/api/sso/session" method="post">
                @foreach ($choices as $choice)
                    <p><button class="btn-login" type="submit" name="membership" value="{{ $choice['id'] }}">{{ $choice['label'] }} – {{ $choice['company'] }}</button></p>
                @endforeach
            </form>
            <p><a href="/login.php">Zur Anmeldung</a></p>
            <noscript>Bitte aktiviere JavaScript, um die Anmeldung abzuschließen.</noscript>
        </section>
    </main>
</body>
</html>
