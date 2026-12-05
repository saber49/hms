<?php
// The installed worker PWA stays within /worker/ when it renders this template.
$workerLogin = $workerLogin ?? false;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <?php if ($workerLogin): ?>
    <meta name="theme-color" content="#0b57d0">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <link rel="manifest" href="/worker/manifest.json">
    <?php endif; ?>
    <script>
    /* Inside the Android app WebView this page is edge-to-edge: the login
       gradient sits under the system bars, so the bars need LIGHT icons.
       window.Capacitor isn't injected on remote pages, but the raw
       androidBridge WebMessageListener is — call the plugin directly. */
    (function () {
        var b = window.androidBridge;
        if (!b || typeof b.postMessage !== 'function') return;
        try {
            b.postMessage(JSON.stringify({
                callbackId: 'login1',
                pluginId: 'DocumentViewer',
                methodName: 'setSystemBarStyle',
                options: { darkIcons: false }
            }));
        } catch (e) {}
    })();
    </script>
    <title>Anmelden — Clood-X</title>
    <link rel="stylesheet" href="/assets/css/roboto.css?v=20261119ms1">
    <link rel="stylesheet" href="/assets/css/md3-tokens.css">
    <link rel="stylesheet" href="/assets/css/material-symbols.css?v=20261119ms1">
    <link rel="stylesheet" href="/assets/css/auth-md3.css?v=20261116ui1">
    <link rel="icon" href="/favicon.ico?v=2" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="/assets/icons/favicon-32.png?v=2">
    <link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png?v=2">
</head>
<body>
    <a href="/landing.html" class="brand-home" title="Zur Startseite">
        <span class="brand-mark"><img src="/assets/img/clood-x-logo.png" alt="Clood-X Logo"></span>
        <span class="brand-name">Clood-X</span>
    </a>

    <div class="login-container">
        <div class="login-logo">
            <div class="icon"><img src="/assets/img/clood-x-logo.png" alt="Clood-X"></div>
            <h1>Clood-X</h1>
            <p>Operations Management System</p>
        </div>

        <div class="login-card">
            <h2>Anmelden</h2>

            <div class="error-message" id="errorMsg">
                <i class="material-symbols-outlined">error</i>
                <span id="errorText"></span>
            </div>

            <form id="loginForm" onsubmit="handleLogin(event)">
                <div class="form-group">
                    <label for="login">E-Mail oder Benutzername</label>
                    <div class="input-wrapper">
                        <i class="material-symbols-outlined">person</i>
                        <input type="text" id="login" placeholder="E-Mail oder Benutzername" required autocomplete="username" autocapitalize="none" spellcheck="false" autofocus>
                    </div>
                </div>

                <div class="form-group">
                    <label for="password">Passwort</label>
                    <div class="input-wrapper">
                        <i class="material-symbols-outlined">lock</i>
                        <input type="password" id="password" placeholder="Passwort eingeben" required autocomplete="current-password">
                    </div>
                </div>

                <div id="loginScope" hidden>
                    <div class="form-group">
                        <label for="loginPortal">Kontotyp</label>
                        <div class="input-wrapper">
                            <i class="material-symbols-outlined">badge</i>
                            <select id="loginPortal">
                                <option value="">Automatisch</option>
                                <option value="worker">Mitarbeiter</option>
                                <option value="customer">Kunde</option>
                                <option value="subcontractor">Nachunternehmer</option>
                                <option value="office">Verwaltung</option>
                            </select>
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn-login" id="btnLogin">
                    <i class="material-symbols-outlined">login</i>
                    <span>Anmelden</span>
                </button>

                <div style="text-align:center;margin-top:18px">
                    <a id="forgotLink" href="<?= $workerLogin ? '/worker/forgot-password.php' : '/forgot-password.php' ?>" style="color: var(--md-sys-color-primary,var(--md-sys-color-primary));text-decoration: none;font-size: 0.85rem;font-weight: 500">
                        Passwort vergessen?
                    </a>
                </div>
                <div style="text-align: center;margin-top: 14px;padding-top: 14px;border-top: 1px solid var(--md-sys-color-outline-variant,var(--md-sys-color-outline));font-size: 0.85rem;color: var(--md-sys-color-on-surface-variant,var(--md-sys-color-on-surface))">
                    Noch kein Konto?
                    <a href="/register.html" style="color: var(--md-sys-color-primary,var(--md-sys-color-primary));text-decoration: none;font-weight: 600">Jetzt registrieren</a>
                </div>
            </form>
        </div>

        <div class="login-footer">
            &copy; <?php echo date('Y'); ?> Clood-X — Alle Rechte vorbehalten<br>
            <a href="/impressum.php" style="color: rgba(255,255,255,.55);text-decoration: none;margin: 0 6px">Impressum</a>·<a href="/datenschutz.php" style="color: rgba(255,255,255,.55);text-decoration: none;margin: 0 6px">Datenschutz</a>·<a href="/agb.php" style="color: rgba(255,255,255,.55);text-decoration: none;margin: 0 6px">AGB</a>
        </div>
    </div>

    <script>
        const API_BASE = window.location.origin + '/api';

        // SECURITY: never allow a real login from inside an iframe (the
        // landing-page demo embed). A session started there would replace
        // the sandboxed demo token with a fully privileged one inside the
        // public demo window. Visitors must open a new tab to log in.
        if (window.top !== window.self) {
            document.addEventListener('DOMContentLoaded', function () {
                document.body.innerHTML =
                    '<div style="min-height: 100vh;display: flex;align-items: center;justify-content: center;font-family: Roboto,sans-serif;background: var(--md-sys-color-primary-container);padding: 24px;text-align: center">' +
                    '<div style="background: var(--md-sys-color-surface-container-lowest);border-radius: 16px;padding: 40px;max-width: 420px;box-shadow: 0 10px 40px color-mix(in srgb, var(--md-sys-color-scrim) 12%, transparent)">' +
                    '<div style="font-size:2rem;margin-bottom:12px">&#128274;</div>' +
                    '<h2 style="margin: 0 0 8px;font-size: 1.2rem;color: var(--md-sys-color-on-surface)">Anmeldung hier nicht m&ouml;glich</h2>' +
                    '<p style="color: var(--md-sys-color-on-surface);font-size: .95rem;margin: 0 0 20px">Dies ist die eingebettete Live-Demo. Bitte &ouml;ffnen Sie die Anmeldung in einem neuen Tab.</p>' +
                    '<a href="/login.php" target="_blank" rel="noopener" style="display: inline-block;background: var(--md-sys-color-primary);color: #fff;padding: 12px 28px;border-radius: 24px;text-decoration: none;font-weight: 600">Login in neuem Tab &ouml;ffnen</a>' +
                    '</div></div>';
            });
            throw new Error('login blocked inside iframe');
        }

        let storedUser = {};
        try {
            storedUser = JSON.parse(localStorage.getItem('hms_user') || '{}') || {};
        } catch (e) {}
        if (storedUser.username === 'demo-viewer') {
            localStorage.removeItem('hms_token');
            localStorage.removeItem('hms_user');
            localStorage.removeItem('hms_tenant');
        }

        const params = new URLSearchParams(location.search);
        const loginScope = document.getElementById('loginScope');
        const loginPortal = document.getElementById('loginPortal');
        const rawPortal = params.get('portal');
        const portalHint = ['office', 'worker', 'customer', 'subcontractor'].includes(rawPortal) ? rawPortal : '';
        const companyHint = params.get('tenant_slug') || '';
        const tenantScope = /^[a-z0-9][a-z0-9_-]{0,99}$/.test(companyHint) ? companyHint : null;
        const workerLogin = <?= $workerLogin ? 'true' : 'false' ?>;
        const forgotLink = document.getElementById('forgotLink');
        function updateRecoveryLink() {
            const portal = loginPortal.value || (workerLogin ? 'worker' : '');
            forgotLink.href = workerLogin && portal === 'worker' ? '/worker/forgot-password.php'
                : '/forgot-password.php' + (portal ? '?portal=' + portal : '');
        }
        loginPortal.value = portalHint;
        loginPortal.addEventListener('change', updateRecoveryLink);
        updateRecoveryLink();
        document.getElementById('login').addEventListener('input', () => {
            if (loginScope.hidden) return;
            loginScope.hidden = true;
            loginPortal.value = portalHint;
            updateRecoveryLink();
            document.getElementById('errorMsg').classList.remove('visible');
        });

        function openPortal(data) {
            const target = new URL(data.redirect, location.origin);
            if (target.origin !== location.origin) throw new Error('Invalid login target');
            switch (data.portal) {
                case 'office':
                    localStorage.setItem('hms_user', JSON.stringify(data.user));
                    localStorage.setItem('hms_tenant', JSON.stringify(data.tenant));
                    localStorage.setItem('hms_token', data.token);
                    break;
                case 'customer':
                    if (!workerLogin || localStorage.getItem('kp_app_shell') !== '1') {
                        localStorage.removeItem('kp_app_shell');
                        localStorage.removeItem('w_kp_token');
                        localStorage.removeItem('w_kp_slug');
                    }
                    localStorage.setItem('kp_token', data.token);
                    break;
                case 'subcontractor':
                    localStorage.setItem('nu_user', JSON.stringify(data.user));
                    localStorage.setItem('nu_token', data.token);
                    break;
                case 'worker':
                    localStorage.removeItem('w_is_admin');
                    localStorage.removeItem('w_ob_label');
                    if (data.must_change_password === true) localStorage.setItem('w_must_change_pw', '1');
                    else localStorage.removeItem('w_must_change_pw');
                    localStorage.setItem('w_user', JSON.stringify(data.user));
                    localStorage.setItem('w_token', data.token);
                    break;
                default:
                    throw new Error('Unknown portal');
            }
            location.replace(target.href);
        }

        async function handleLogin(e) {
            e.preventDefault();
            if (window.top !== window.self) return;
            const btn = document.getElementById('btnLogin');
            if (btn.disabled) return;
            const errorDiv = document.getElementById('errorMsg');
            const errorText = document.getElementById('errorText');

            btn.disabled = true;
            btn.innerHTML = '<i class="material-symbols-outlined ms-spin">progress_activity</i> Anmelden...';
            errorDiv.classList.remove('visible');

            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 15000);
            try {
                const res = await fetch(API_BASE + '/web-login', {
                    method: 'POST', cache: 'no-store', signal: controller.signal,
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        login: document.getElementById('login').value.trim(),
                        password: document.getElementById('password').value,
                        portal: loginPortal.value || null,
                        tenant_slug: tenantScope
                    })
                });

                const data = await res.json().catch(() => ({}));

                if (res.ok && data.token) {
                    openPortal(data);
                    return;
                }
                errorText.textContent = res.status === 429
                    ? 'Zu viele Anmeldeversuche. Bitte warte kurz und versuche es erneut.'
                    : (data.error || 'Anmeldung fehlgeschlagen');
                errorDiv.classList.add('visible');
                if (res.status === 409 && data.code === 'login_scope_required') {
                    const needsType = !loginPortal.value;
                    errorText.textContent = needsType
                        ? 'Dieser Anmeldename passt zu mehreren Konten. Bitte wähle deinen Kontotyp.'
                        : 'Dieser Anmeldename ist für mehrere Konten dieses Typs vergeben. Verwende, falls vorhanden, eine andere Anmeldekennung oder wende dich an deinen Administrator.';
                    loginScope.hidden = false;
                    loginPortal.focus();
                }
                btn.disabled = false;
                btn.innerHTML = '<i class="material-symbols-outlined">login</i> Anmelden';
            } catch (err) {
                errorText.textContent = 'Verbindungsfehler. Bitte versuchen Sie es erneut.';
                errorDiv.classList.add('visible');
                btn.disabled = false;
                btn.innerHTML = '<i class="material-symbols-outlined">login</i> Anmelden';
            } finally {
                clearTimeout(timeout);
            }
        }
    </script>
</body>
</html>
