const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function loadTerminal() {
    const box = { innerHTML: '', textContent: '' };
    const buttons = [];
    const context = {
        window: { location: { origin: 'http://test.invalid' } }, console,
        document: {
            addEventListener() {},
            getElementById: () => box,
            querySelectorAll: () => buttons,
            createElement: () => ({ className: '', textContent: '', remove() {} }),
            body: { appendChild() {} },
        },
    };
    vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../frontend/wachbuch/terminal.js'), 'utf8'), context);
    return { context, box, buttons };
}

function renderOneWorker(context, buttons, name) {
    vm.runInContext(`
        T.status = { geplant: [{ dienst_nr: 'W1', name: ${JSON.stringify(name)}, plan_von: '06:00', plan_bis: '18:00' }] };
        tWerBistDu();
    `, context);
    // The real DOM parses innerHTML into one button per worker; emulate it.
    buttons.length = 0;
    const handlers = {};
    buttons.push({ dataset: { tIdx: '0' }, addEventListener: (ev, fn) => { handlers[ev] = fn; } });
    // Re-run the binding part by re-invoking tWerBistDu with the mock in place.
    vm.runInContext('tWerBistDu()', context);
    return handlers;
}

test('worker names with apostrophes reach the PIN dialog unmodified', () => {
    const { context, buttons } = loadTerminal();
    vm.runInContext(`tPinDialog = (dn, n) => { window._args = [dn, n]; }`, context);
    const handlers = renderOneWorker(context, buttons, "O'Neill");
    assert.ok(handlers.click, 'click handler must be registered');
    handlers.click();
    assert.equal(JSON.stringify(context.window._args), JSON.stringify(['W1', "O'Neill"]));
});

test('no worker data is interpolated into inline handler code', () => {
    const source = fs.readFileSync(path.join(__dirname, '../frontend/wachbuch/terminal.js'), 'utf8');
    assert.ok(!/on(?:click|submit)="[^"]*\$\{/.test(source), 'inline handler must not interpolate values');
    assert.ok(!source.includes("tPinDialog('${"), 'PIN dialog must be bound via listeners');
});

test('a hostile worker name cannot execute as JavaScript', () => {
    const { context, box } = loadTerminal();
    const payload = `');window.auditMarker=1;//`;
    vm.runInContext(`
        T.status = { geplant: [{ dienst_nr: 'W1', name: ${JSON.stringify(payload)}, plan_von: '06:00', plan_bis: '18:00' }] };
        tWerBistDu();
    `, context);
    assert.equal(context.window.auditMarker, undefined);
    for (const handler of box.innerHTML.matchAll(/on(?:click|submit)="([^"]*)"/g)) {
        assert.ok(!handler[1].includes('auditMarker'));
        assert.ok(!handler[1].includes('dienst_nr'));
    }
});

function exportContext(response) {
    const { context } = loadTerminal();
    const links = [], errors = [], timers = [], revoked = [];
    const storage = new Map([['qmt_token', 'terminal-test-token']]);
    context.localStorage = { getItem: key => storage.get(key), removeItem: key => storage.delete(key) };
    context.fetch = async (url, options) => { context.request = { url, options }; return response; };
    context.URL = { createObjectURL: () => 'blob:test', revokeObjectURL: url => revoked.push(url) };
    context.setTimeout = callback => timers.push(callback);
    context.showToast = message => errors.push(message);
    context.document.createElement = () => {
        const link = { click() { links.push(this); }, remove() {} };
        return link;
    };
    vm.runInContext("T.status = { wachperson: { dienst_nr: 'W1' } }", context);
    return { context, links, errors, timers, revoked, storage };
}

test('terminal PDF downloads with bearer auth, no token URL, and blob cleanup', async () => {
    const response = new Response('%PDF-1.7\nTest', { headers: {
        'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="Wachbuch_Schicht_1.pdf"',
    } });
    const { context, links, errors, timers, revoked } = exportContext(response);
    const button = { innerHTML: 'Schicht als PDF', disabled: false };
    await context.tWachbuchPdf(button);
    assert.equal(context.request.url, 'http://test.invalid/api/qm-terminal/wachbuch/pdf');
    assert.equal(context.request.options.headers.Authorization, 'Bearer terminal-test-token');
    assert.equal(context.request.options.cache, 'no-store');
    assert.equal(links.length, 1);
    assert.equal(links[0].download, 'Wachbuch_Schicht_1.pdf');
    assert.equal(button.disabled, false);
    assert.deepEqual(errors, []);
    timers.forEach(callback => callback());
    assert.deepEqual(revoked, ['blob:test']);
});

test('failed or invalid PDF responses are never downloaded', async () => {
    for (const response of [
        new Response('{"error":"Nicht erlaubt"}', { status: 403 }),
        new Response('<html>Login</html>', { headers: { 'Content-Type': 'text/html' } }),
        new Response('Not a PDF', { headers: { 'Content-Type': 'application/pdf' } }),
        new Response('{}', { status: 429 }),
    ]) {
        const { context, links, errors } = exportContext(response);
        // Auth refresh is tested by the existing login flow, not this export unit.
        context.tStart = () => {};
        const button = { innerHTML: 'PDF', disabled: false };
        await context.tWachbuchPdf(button);
        assert.equal(links.length, 0);
        assert.equal(errors.length, 1);
        assert.equal(button.disabled, false);
    }
});

test('expired PDF authentication clears the terminal session', async () => {
    const { context, links, storage } = exportContext(new Response('{}', { status: 401 }));
    await context.tWachbuchPdf({ innerHTML: 'PDF', disabled: false });
    assert.equal(storage.has('qmt_token'), false);
    assert.equal(links.length, 0);
});

test('switching the guard while a PDF is generated prevents the download', async () => {
    const response = new Response('%PDF-1.7\nTest', { headers: { 'Content-Type': 'application/pdf' } });
    const { context, links } = exportContext(response);
    const pending = context.tWachbuchPdf({ innerHTML: 'PDF', disabled: false });
    vm.runInContext("T.status.wachperson.dienst_nr = 'W2'", context);
    await pending;
    assert.equal(links.length, 0);
});
