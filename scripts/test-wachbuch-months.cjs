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
        qmDate: value => value.split('-').reverse().join('.'),
        qmTime: value => value?.slice(11, 16) || '',
        qmDT: value => value ? value.slice(0, 10).split('-').reverse().join('.') + ' ' + value.slice(11, 16) : '',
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

test('only staffed days are blue and archived days stay accessible', async () => {
    const { context, node } = harness();
    const datum = '2026-11-30';
    context.qmGet = async () => ({ ok: true, data: { tage: [
        { datum, eintraege: 1, fotos: 0, vorkommnisse: 0, status: 'abgeschlossen', team_geplant: false },
        { datum: '2026-11-28', eintraege: 0, status: 'geplant', team_geplant: true },
    ] } });
    await context.qmTageLaden('2026-11');
    const html = node('qmTage_2026-11').innerHTML;
    assert.match(html, /qm-kalender-wochentag[^>]*>Mo<\/span>.*qm-kalender-wochentag[^>]*>So<\/span>/);
    assert.equal((html.match(/<button /g) || []).length, 2);
    assert.match(html, /class="qm-kalender-tag qm-kalender-besetzt" id="qmKalenderTag_2026-11-28"/);
    assert.match(html, /class="qm-kalender-tag" id="qmKalenderTag_2026-11-30"/);
    assert.match(html, /id="qmKalenderTag_2026-11-30" aria-haspopup="dialog"[\s\S]*onclick="qmTagOeffnen\('2026-11-30'\)"/);
    assert.match(html, /class="qm-kalender-leer" aria-hidden="true">29<\/span>/);
    assert.doesNotMatch(html, /tabpanel|qm-eintrag-body/);
});

test('the report tab swaps panels in place and preserves the draft', () => {
    const { context } = harness();
    const tabs = ['team', 'log', 'pdf'].map(key => ({
        dataset: { wbTab: key }, setAttribute(_, value) { this.selected = value === 'true'; },
        getAttribute: () => 'pane_' + key,
    }));
    const team = {}, log = {}, pdf = {}, field = { value: '' };
    const parts = { '#pane_team': team, '#pane_log': log, '#pane_pdf': pdf, '.qm-bericht': {}, '#qmBerichtGrund_2026-12-04': field };
    const dlg = { dataset: { obj: 'A', tag: '2026-12-04' }, querySelectorAll: () => tabs, querySelector: key => parts[key] };
    const calls = [];
    context.qmBerichtLaden = (...args) => calls.push(args);
    context.qmTagTabWaehlen(dlg, 'pdf');
    assert.equal(team.hidden, true);
    assert.equal(log.hidden, true);
    assert.equal(pdf.hidden, false);
    assert.equal(tabs[0].tabIndex, -1);
    assert.equal(tabs[2].selected, true);
    field.value = 'Details being entered';
    context.qmTagTabWaehlen(dlg, 'log');
    delete dlg.dataset.reportLoaded;
    context.qmTagTabWaehlen(dlg, 'pdf');
    assert.deepEqual(calls, [['A', '2026-12-04']]);
    assert.equal(field.value, 'Details being entered');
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

test('one shift card groups its workers by Einsatz and keeps office and historical entries available separately', () => {
    const { context } = harness();
    context.qmTime = () => '08:00';
    context.qmCan = () => false;
    const sheets = [
        { id: 1, einsatz_id: 'late', dienst_nr: 'A', name: 'Worker Late', plan_von: '17:00', plan_bis: '23:00' },
        { id: 2, einsatz_id: 'morning', dienst_nr: 'B', name: 'Worker One', plan_von: '06:00', plan_bis: '14:00' },
        { id: 3, einsatz_id: 'morning', dienst_nr: 'C', name: 'Worker Two', plan_von: '06:00', plan_bis: '14:00' },
        { id: 4, einsatz_id: 'other-morning', dienst_nr: 'D', name: 'Worker Other', plan_von: '06:00', plan_bis: '14:00' },
        { id: 5, einsatz_id: null, name: 'Büro' },
    ];
    const entries = [{ id: 101, blatt_id: 3, nr: 1, art: 'notiz', art_label: 'Notiz', text: 'Morning note', quelle: 'app' }];
    const html = context.qmSchichtenHtml(sheets, entries, '2026-12-04', new Set(['shift-morning']));
    const panels = [...html.matchAll(/<details[^>]*data-wb-panel="([^"]+)"([^>]*)>([\s\S]*?)<\/details>/g)];
    assert.match(html, /3 Schichten/);
    assert.deepEqual(panels.map(m => m[1]), ['shift-morning', 'shift-other-morning', 'shift-late', 'other']);
    assert.match(panels[0][2], /open/);
    assert.match(panels[0][3], /Frühschicht[\s\S]*06:00 – 14:00/);
    assert.match(panels[0][3], /2 Wachpersonen/);
    assert.match(panels[0][3], /Worker One[\s\S]*Worker Two[\s\S]*Morning note/);
    assert.doesNotMatch(panels[1][3], /Morning note/);
    assert.match(panels[2][3], /Abendschicht/);
    assert.match(panels[3][3], /Einträge ohne Schicht[\s\S]*Büro/);
});

test('a response from the previous day cannot overwrite the current day state', async () => {
    const { context, qm, node } = harness();
    const date = '2026-12-04';
    const row = node('qmWbTagDialog');
    const box = node('day-body');
    row.open = true;
    row.dataset = { obj: 'A', tag: date };
    row.querySelector = () => box;
    box.innerHTML = 'previous dialog';
    qm.wb.tag = date;
    let resolve;
    context.qmGet = () => new Promise(r => { resolve = r; });
    const pending = context.qmTagLaden(date);
    qm.wb.tag = '2026-12-03';
    qm.cache.tag = { datum: qm.wb.tag };
    resolve({ ok: true, data: { datum: date, blaetter: [], eintraege: [] } });
    await pending;
    assert.equal(qm.cache.tag.datum, '2026-12-03');
    assert.equal(box.innerHTML, 'loading');
});

test('before the first sheet exists, only the team view can grant access to eligible members', () => {
    const { context } = harness();
    context.qmBadge = text => text;
    const plan = [{ einsatz_id: 'planned', plan_von: '14:00', plan_bis: '19:00', schreiber: null,
        geplantes_team: [{ dienst_nr: 'W1', name: 'Worker One', foto: '/uploads/w1.png', auswaehlbar: true },
            { name: 'External Worker', nachunternehmer: true, auswaehlbar: false }] }];
    const html = context.qmSchichtenHtml([], [], '2026-12-04', new Set(), plan);
    assert.match(html, /1 Schicht[\s\S]*14:00 – 19:00/);
    assert.doesNotMatch(html, /Wachbuch freigeben|<select/);
    const team = context.qmWbTeamHtml(plan, true);
    assert.match(team, /data-shift="planned"[\s\S]*src="\/uploads\/w1.png"[\s\S]*Worker One[\s\S]*data-worker="W1"/);
    assert.match(team, /External Worker/);
    assert.equal((team.match(/data-worker=/g) || []).length, 1);
    assert.doesNotMatch(context.qmWbTeamHtml(plan, false), /data-worker=/);
    plan[0].schreiber = 'W1';
    assert.match(context.qmWbTeamHtml(plan, true), /Führt das Wachbuch/);
    assert.doesNotMatch(context.qmWbTeamHtml(plan, true), /data-worker=/);
});

test('object defaults group exact time slots and use Material photo options', () => {
    const { context } = harness();
    const shifts = [
        { standard_zeitfenster: '12:00-22:00', standard_schreiber: { dienst_nr: 'W0', name: 'Saved Worker' },
            geplantes_team: [{ dienst_nr: 'W1', name: 'Noon Worker', foto: '/uploads/worker.jpg', auswaehlbar: true }] },
        { standard_zeitfenster: '12:00-22:00', geplantes_team: [{ dienst_nr: 'W3', name: 'Second Noon Worker', auswaehlbar: true }] },
        { standard_zeitfenster: '23:00-07:00', geplantes_team: [{ dienst_nr: 'W2', name: 'Night Worker', auswaehlbar: true },
            { name: 'External Worker', auswaehlbar: false }] },
        { standard_zeitfenster: '12:00-21:00', geplantes_team: [{ dienst_nr: 'W4', name: 'Other End Time', auswaehlbar: true }] },
    ];
    const html = context.qmWbStandardsHtml(true, shifts);
    const noon = html.match(/data-slot="12:00-22:00"[\s\S]*?<\/md-outlined-select>/)[0];
    const night = html.match(/data-slot="23:00-07:00"[\s\S]*?<\/md-outlined-select>/)[0];
    assert.equal((html.match(/<md-outlined-select /g) || []).length, 3);
    assert.match(noon, /value="W0" selected>[\s\S]*Saved Worker[\s\S]*Nicht im Team dieses Tages/);
    assert.match(noon, /src="\/uploads\/worker\.jpg"[\s\S]*Noon Worker[\s\S]*Second Noon Worker/);
    assert.doesNotMatch(noon, /Night Worker|Other End Time/);
    assert.match(night, /Night Worker/);
    assert.doesNotMatch(night, /Noon Worker|External Worker/);
    assert.match(html, /23:00 – 07:00 \(\+1 Tag\)/);
    assert.equal(context.qmWbStandardsHtml(false, shifts), '');
});

test('saving defaults sends only changed time slots, with null to clear', () => {
    const { context } = harness();
    const fields = [
        { value: '', dataset: { slot: '05:00-17:00', saved: 'W1' } },
        { value: 'W2', dataset: { slot: '12:00-22:00', saved: '' } },
        { value: 'W3', dataset: { slot: '23:00-07:00', saved: 'W3' } },
    ];
    assert.deepEqual(JSON.parse(JSON.stringify(context.qmWbStandardsAenderungen({ querySelectorAll: () => fields }))),
        { '05:00-17:00': null, '12:00-22:00': 'W2' });
});

test('one shift has one title and shows clock times beside the worker, before the notes', () => {
    const { context } = harness();
    context.qmCan = () => false;
    const datum = '2026-12-04';
    const stamp = t => `${datum} ${t}:00`;
    const blatt = { id: 1, einsatz_id: 'S', dienst_nr: 'W', name: 'Mina Adler',
        dienstbeginn_am: stamp('02:34'), dienstende_am: stamp('02:35') };
    const start = { id: 1, blatt_id: 1, art: 'dienstbeginn', text: 'Automatic clock-in', auto: true };
    const end = { id: 2, blatt_id: 1, art: 'dienstende', text: 'Automatic clock-out', auto: true };
    const note = { id: 3, blatt_id: 1, art: 'notiz', art_label: 'Notiz', text: 'Rundgang abgeschlossen.', erfasst_von: blatt.name };
    const render = (b, entries) => context.qmSchichtenHtml([b], entries, datum, null);
    const html = render(blatt, [start, note, end]);
    assert.equal((html.match(/1 Schicht</g) || []).length, 1);
    assert.match(html, /1 Wachperson/);
    assert.match(html, /Mina Adler[\s\S]*Dienstbeginn <strong>02:34[\s\S]*Dienstende <strong>02:35[\s\S]*04\.12\.2026[\s\S]*Rundgang abgeschlossen/);
    assert.equal((html.match(/Mina Adler/g) || []).length, 1);
    assert.doesNotMatch(html, /Automatic clock-/);
    assert.doesNotMatch(render({ ...blatt, dienstende_am: null }, [start, note]), /Dienstende/);
    assert.match(render(blatt, [end, { ...note, art: 'berichtigung', ref_id: end.id }]), /id="qmE_2"/);
    assert.match(render({ ...blatt, dienstbeginn_am: null }, [start]), /Automatic clock-in/);
});
