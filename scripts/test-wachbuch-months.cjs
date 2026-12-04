const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function harness() {
    const nodes = new Map();
    const node = id => {
        if (!nodes.has(id)) nodes.set(id, { innerHTML: '', dataset: {}, querySelectorAll: () => [] });
        return nodes.get(id);
    };
    const qm = { wb: { obj: 'A', monat: '', tag: '' }, cache: {} };
    const context = {
        qm, window: {}, currentPage: 'dashboard', QM_API: '/api/qm', URLSearchParams,
        document: { getElementById: node }, loadPage: () => {},
        qmE: value => String(value ?? ''), qmIcon: () => '', qmLabel: () => 'Wachbuch',
        qmBadge: () => '', qmLoading: () => 'loading', qmEmpty: (_, text) => text,
        qmHeute: () => '2026-12-01',
    };
    vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../frontend/assets/js/qm/02-qm-wachbuch.js'), 'utf8'), context);
    const months = [{ monat: '2026-11', tage: 2, eintraege: 22, vorkommnisse: 1 }];
    context.qmGet = async () => ({ ok: true, data: { monate: months } });
    return { context, qm, node, nodes, months };
}

test('opening an Objekt without a date does not force today into the URL', () => {
    const { context, qm } = harness();
    context.qmWbOeffne('A');
    assert.equal(qm.wb.tag, '');
    assert.equal(qm.wb.monat, '');
    assert.equal(context.window._pageParams.has('datum'), false);
});

test('a dated notification retains its requested day and month', () => {
    const { context, qm } = harness();
    context.qmWbOeffne('A', '2026-11-29');
    assert.equal(qm.wb.monat, '2026-11');
    assert.equal(context.window._pageParams.get('datum'), '2026-11-29');
});

test('a correction focuses the original entry without changing the page fragment', () => {
    const { context, qm, node } = harness();
    context.qmTime = () => '08:00';
    context.qmCan = () => false;
    context.window.location = { hash: '#qm_wachbuch' };
    qm.cache.tag = { eintraege: [{ id: 8, nr: 2 }] };
    const correction = { id: 9, ref_id: 8, art: 'berichtigung', art_label: 'Berichtigung', details: {} };
    assert.match(context.qmEintragHtml(correction), /onclick="qmEintragZeigen\(8\)"/);
    assert.doesNotMatch(context.qmEintragHtml(correction), /href="#qmE_/);
    const events = [];
    node('qmE_8').focus = () => events.push('focus');
    node('qmE_8').closest = () => null;
    node('qmE_8').classList = { add: name => events.push(name) };
    node('qmE_8').scrollIntoView = options => events.push(options.block);
    context.qmEintragZeigen(8);
    assert.deepEqual(events, ['qm-eintrag-ziel', 'focus', 'center']);
    assert.equal(context.window.location.hash, '#qm_wachbuch');
    qm.cache.tag.eintraege = [];
    assert.doesNotMatch(context.qmEintragHtml(correction), /qmEintragZeigen/);
});

test('November records are shown without inventing an empty December', async () => {
    const { context, qm, node, months } = harness();
    qm.wb.monat = '2026-12';
    await context.qmObjektLaden();
    assert.equal(qm.wb.monat, '2026-11');
    assert.match(node('qmWbMonate').innerHTML, /data-monat="2026-11" open/);
    assert.doesNotMatch(node('qmWbMonate').innerHTML, /Dezember|2026-12/);
    assert.equal(months.length, 1, 'response data is not mutated');
});

test('explicit empty-day links remain scoped to the requested month without hiding other months', async () => {
    const { context, qm, node } = harness();
    context.qmWbOeffne('A', '2026-12-01');
    await context.qmObjektLaden();
    assert.match(node('qmWbMonate').innerHTML, /data-monat="2026-12" open/);
    assert.match(node('qmWbMonate').innerHTML, /data-monat="2026-11"/);
});

test('a truly empty Objekt gets an Objekt-level empty state, not a fabricated month', async () => {
    const { context, node } = harness();
    context.qmGet = async () => ({ ok: true, data: { monate: [] } });
    await context.qmObjektLaden();
    assert.match(node('qmWbMonate').innerHTML, /Für dieses Objekt sind noch keine/);
    assert.doesNotMatch(node('qmWbMonate').innerHTML, /data-monat/);
});

test('a month-level empty message names its month rather than implying the whole log is empty', async () => {
    const { context, node } = harness();
    context.qmGet = async () => ({ ok: true, data: { tage: [] } });
    await context.qmTageLaden('2026-12');
    assert.match(node('qmTage_2026-12').innerHTML, /Dezember 2026/);
    assert.match(node('qmTage_2026-12').innerHTML, /Andere Monate/);
});

test('each day offers a native button and toggling updates both its panel and expanded state', async () => {
    const { context, qm, node } = harness();
    const datum = '2026-11-30';
    context.qmGet = async () => ({ ok: true, data: { tage: [
        { datum, wachpersonen: ['Max Test'], eintraege: 1, fotos: 0, vorkommnisse: 0, status: 'abgeschlossen' },
    ] } });
    await context.qmTageLaden('2026-11');
    assert.match(node('qmTage_2026-11').innerHTML, /<button type="button"[^>]*aria-expanded="false" aria-controls="qmTag_2026-11-30"/);

    const panel = node('qmTag_' + datum);
    const attrs = { 'aria-controls': 'qmTag_' + datum, 'aria-expanded': 'false' };
    const button = node('qmTagToggle_' + datum);
    button.getAttribute = name => attrs[name];
    button.setAttribute = (name, value) => { attrs[name] = value; };
    context.document.querySelectorAll = () => attrs['aria-expanded'] === 'true' ? [button] : [];
    context.qmTagLaden = date => {
        assert.equal(date, datum);
        panel.hidden = false;
        button.setAttribute('aria-expanded', 'true');
    };
    context.qmTagToggle(datum);
    assert.equal(qm.wb.tag, datum);
    assert.equal(panel.hidden, false);
    assert.equal(attrs['aria-expanded'], 'true');
    context.qmTagToggle(datum);
    assert.equal(qm.wb.tag, '');
    assert.equal(panel.hidden, true);
    assert.equal(attrs['aria-expanded'], 'false');
});

test('late day responses cannot modify another Objekt or a replaced view', async () => {
    for (const change of ['object', 'view']) {
        const { context, qm, node, nodes } = harness();
        let resolve;
        context.qmGet = () => new Promise(r => { resolve = r; });
        const oldBox = node('qmTage_2026-11');
        const request = context.qmTageLaden('2026-11');
        if (change === 'object') qm.wb.obj = 'B';
        else nodes.set('qmTage_2026-11', { innerHTML: 'new view', dataset: {} });
        resolve({ ok: true, data: { tage: [] } });
        await request;
        assert.equal(oldBox.innerHTML, 'loading');
        if (change === 'view') assert.equal(node('qmTage_2026-11').innerHTML, 'new view');
    }
});
