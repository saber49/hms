const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function loadUsers(permissions = ['users.manage']) {
    const context = {
        API: {}, API_BASE: '/api', window: {}, console,
        hasPermission: key => permissions.includes(key),
    };
    vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../frontend/assets/js/users.js'), 'utf8'), context);
    return context;
}

test('custom role labels and timestamps are text, not executable HTML', () => {
    const context = loadUsers();
    const html = vm.runInContext(`(() => {
        USERS.state.roleLabels.audit_role = '<img src=x onerror="window.audit=1">';
        return userCardHtml({id: 7, role: 'audit_role', full_name: 'Audit', username: 'audit',
            aktiv: 1, last_login: '<img src=x onerror=alert(1)>'});
    })()`, context);
    assert.ok(!html.includes('<img'));
    assert.ok(html.includes('&lt;img'));
});

test('delete-user handlers never embed a username as JavaScript', () => {
    const context = loadUsers();
    const html = vm.runInContext(`userCardHtml({id: 7, role: 'viewer', username: "');window.audit=1;//", aktiv: 1})`, context);
    assert.ok(html.includes('onclick="deleteUser(7)"'));
    for (const handler of html.matchAll(/onclick="([^"]*)"/g)) assert.ok(!handler[1].includes('window.audit'));
});

test('delete-role handlers never embed labels and protected roles are disabled', async () => {
    const context = loadUsers();
    context.apiGet = async () => [{
        id: 9, label: "');window.audit=1;//", permissions: [], user_count: 1, manageable: false,
    }];
    let html;
    context.openUsersDialog = (_title, body) => { html = body; };
    await vm.runInContext('openRolesModal()', context);
    assert.ok(html.includes('onclick="deleteRole(9)" disabled'));
    for (const handler of html.matchAll(/onclick="([^"]*)"/g)) assert.ok(!handler[1].includes('window.audit'));
});

test('users.view allows viewing but renders no account mutation controls', async () => {
    const context = loadUsers(['users.view']);
    assert.equal(vm.runInContext('_hasViewPerm()', context), true);
    const html = vm.runInContext("userCardHtml({id: 7, role: 'viewer', username: 'audit', aktiv: 1, manageable: true})", context);
    assert.ok(!html.includes('onclick='));
    // These entry points must return before reading the DOM or making requests.
    for (const call of ['openUserModal()', 'saveUser(7)', 'deleteUser(7)', 'deactivateUser(7)', 'openRolesModal()', 'openRoleEditor(9)', 'saveRole(9)', 'deleteRole(9)']) {
        await vm.runInContext(call, context);
    }
});

test('editing an empty permission list preserves it and keeps legacy scope choices', async () => {
    const context = loadUsers();
    context.apiGet = async () => ({
        id: 7, role: 'viewer', username: 'audit', permissions: [], allowed_bereiche: ['Legacy'],
    });
    let html;
    context.openUsersDialog = (_title, body) => { html = body; };
    context.bindUserModal = () => {};
    vm.runInContext(`USERS.state.registry = {groups: [], bereiche: ['Alpha'],
        presets: [{key: 'viewer', label: 'Viewer', permissions: ['dashboard.view']}]}`, context);
    await vm.runInContext('openUserModal(7)', context);
    assert.equal(context.window._uInitialPerms.length, 0);
    assert.ok(html.includes('value="Legacy" checked'));
});

test('a scoped creator can select the only catalog Bereich without defaulting to all', async () => {
    const context = loadUsers();
    context.window.CURRENT_USER = {allowed_bereiche: ['Alpha']};
    let html;
    context.openUsersDialog = (_title, body) => { html = body; };
    context.bindUserModal = () => {};
    vm.runInContext("USERS.state.registry = {groups: [], presets: [], bereiche: ['Alpha']}", context);
    await vm.runInContext('openUserModal()', context);
    assert.ok(html.includes('value="Alpha" checked'));
});
