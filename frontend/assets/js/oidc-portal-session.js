(() => {
    'use strict';

    const form = document.getElementById('ssoChoice');
    const message = document.getElementById('ssoMessage');
    const buttons = [...form.querySelectorAll('button[name="membership"]')];
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let submitted = false;

    function enter(data) {
        const target = new URL(data.redirect, location.origin);
        if (!data.token || target.origin !== location.origin) throw new Error('Invalid session response');
        switch (data.portal) {
            case 'office':
                localStorage.setItem('hms_user', JSON.stringify(data.user));
                localStorage.setItem('hms_tenant', JSON.stringify(data.tenant));
                localStorage.setItem('hms_token', data.token);
                break;
            case 'customer':
                localStorage.removeItem('kp_app_shell');
                localStorage.setItem('kp_token', data.token);
                break;
            case 'subcontractor':
                localStorage.setItem('nu_user', JSON.stringify(data.user));
                localStorage.setItem('nu_token', data.token);
                break;
            case 'worker':
                localStorage.removeItem('w_is_admin');
                localStorage.setItem('w_user', JSON.stringify(data.user));
                localStorage.setItem('w_token', data.token);
                break;
            default:
                throw new Error('Unknown portal');
        }
        location.replace(target.href);
    }

    async function open(membership) {
        if (submitted) return;
        submitted = true;
        buttons.forEach(button => { button.disabled = true; });
        message.textContent = 'Anmeldung wird abgeschlossen...';
        try {
            const response = await fetch(form.action, {
                method: 'POST', mode: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ membership }),
            });
            const data = await response.json();
            if (!response.ok) {
                message.textContent = data.error || 'Bitte melde dich erneut an.';
                return;
            }
            enter(data);
        } catch {
            message.textContent = 'Anmeldung konnte nicht abgeschlossen werden. Bitte melde dich erneut an.';
        }
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (event.submitter) open(event.submitter.value);
    });
    if (buttons.length === 1) open(buttons[0].value);
})();
