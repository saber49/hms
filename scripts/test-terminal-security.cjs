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
