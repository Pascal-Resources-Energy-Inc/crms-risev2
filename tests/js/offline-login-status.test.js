const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const html = fs.readFileSync(path.join(__dirname, '../../public/offline/login.html'), 'utf8');
const source = [...html.matchAll(/<script\b(?![^>]*src=)[^>]*>([\s\S]*?)<\/script>/g)]
    .map(match => match[1]).find(script => script.includes('function updateNetworkStatusWithCheck'));

test('login connectivity changes update the badge and resume sync without automatic modals', async () => {
    let reachable = true;
    const modals = [], events = [], nodes = { networkStatus: {}, networkStatusText: {} };
    const context = vm.createContext({
        AbortController, setTimeout, clearTimeout, URL,
        setInterval: () => 1, clearInterval() {}, navigator: { onLine: true },
        document: { getElementById: id => nodes[id] },
        fetch: async () => ({ ok: reachable }),
        CustomEvent: class { constructor(type) { this.type = type; } },
        Swal: { async fire(options) { modals.push(options); return {}; } },
        window: { location: { href: 'https://example.test/team/offline/login.html' }, addEventListener() {}, dispatchEvent: event => events.push(event.type) }
    });
    vm.runInContext(source, context);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(nodes.networkStatusText.textContent, 'Connected');
    assert.equal(nodes.networkStatus.className, 'network-status online');
    reachable = false; await vm.runInContext('updateNetworkStatusWithCheck()', context);
    assert.equal(nodes.networkStatusText.textContent, 'Offline');
    reachable = true; await vm.runInContext('updateNetworkStatusWithCheck()', context);
    await vm.runInContext('updateNetworkStatusWithCheck()', context);
    assert.equal(nodes.networkStatusText.textContent, 'Connected');
    assert.deepEqual(events, ['offline-connection-restored']);
    assert.equal(modals.length, 0);
    await vm.runInContext('toggleNetworkMode()', context);
    assert.equal(modals.length, 1);
    assert.equal(modals[0].title, 'Switch to Online Mode?');
});

test('automatic updates wait for entered credentials and an in-flight offline login without saving the password', () => {
    const authSource = [...html.matchAll(/<script\b(?![^>]*src=)[^>]*>([\s\S]*?)<\/script>/g)]
        .map(match => match[1]).find(script => script.includes('function handleOfflineLogin'));
    const handlers = {}, nodes = { email: { value: '' }, password: { value: '' } };
    const context = vm.createContext({ document: { getElementById: id => nodes[id] },
        window: { addEventListener: (name, handler) => { handlers[name] = handler; } } });
    vm.runInContext(authSource, context);
    const blocked = () => { let prevented = false; handlers['offline-before-update']({ detail: { automatic: true }, preventDefault() { prevented = true; } }); return prevented; };
    assert.equal(blocked(), false);
    nodes.email.value = 'example@example.invalid'; assert.equal(blocked(), true);
    nodes.email.value = ''; nodes.password.value = 'unsaved-example'; assert.equal(blocked(), true);
    assert.equal(nodes.password.value, 'unsaved-example');
    nodes.password.value = ''; vm.runInContext('offlineLoginPending = true', context); assert.equal(blocked(), true);
    vm.runInContext('offlineLoginPending = false', context); assert.equal(blocked(), false);
});

const loginAuthSource = [...html.matchAll(/<script\b(?![^>]*src=)[^>]*>([\s\S]*?)<\/script>/g)]
    .map(match => match[1]).find(script => script.includes('function handleOfflineLogin'));
const savedUser = { id: 42, name: 'Example Dealer', email: 'dealer@example.invalid', role: 'Dealer' };
const savedGrant = { user: savedUser, credential_version: 'current-password-version', expires_at: '2099-01-01T00:00:00Z' };
const jsonResponse = (body, status = 200) => ({ ok: status >= 200 && status < 300, status, json: async () => structuredClone(body) });

function loginHarness({ online = true, fetcher, data = {}, auth = {}, tokenField = 'meta' } = {}) {
    const calls = [], alerts = [];
    const nodes = {
        email: { value: ' dealer@example.invalid ' }, password: { value: 'example-password' },
        selectedRoleInput: { value: 'Dealer' }, signinButton: { disabled: false, textContent: 'Sign in' }, loader: { style: {} }
    };
    const offlineAuth = {
        async authenticate(identifier, password, role) { calls.push({ type: 'authenticate', identifier, password, role }); return structuredClone(savedUser); },
        async startSession(user) { calls.push({ type: 'session', user }); },
        async revoke(id) { calls.push({ type: 'revoke', id }); },
        async forget(id) { calls.push({ type: 'forget', id }); },
        async enroll(grant, password, identifier) { calls.push({ type: 'enroll', grant, password, identifier }); return { user: { ...savedUser, offlineExpiresAt: grant.expires_at } }; },
        ...auth
    };
    const offlineData = {
        async refresh() { calls.push({ type: 'refresh' }); return { user: savedUser, offline_login: structuredClone(savedGrant) }; },
        async refreshAssets() { calls.push({ type: 'files' }); return { success: true }; },
        ...data
    };
    const context = vm.createContext({
        AbortController, setTimeout, clearTimeout, URL, URLSearchParams,
        navigator: { onLine: online }, document: { getElementById: id => nodes[id] },
        DOMParser: class { parseFromString(html, format) {
            assert.equal(format, 'text/html'); assert.match(html, /secure-token/);
            return { querySelector(selector) {
                if (tokenField === 'meta' && selector === 'meta[name="csrf-token"]') return { getAttribute: name => name === 'content' ? 'secure-token' : null };
                if (tokenField === 'input' && selector === 'input[name="_token"]') return { value: 'secure-token' };
                return null;
            } };
        } },
        async fetch(url, options) {
            calls.push({ type: 'fetch', url, ...options });
            if (fetcher) return fetcher(url, options);
            if (options.method === 'POST') return jsonResponse({ success: true, user: savedUser, offline_login: savedGrant, redirect: '/team/home' });
            return { ok: true, status: 200, text: async () => '<meta name="csrf-token" content="secure-token">' };
        },
        Swal: { async fire(value) { alerts.push(value); } },
        OfflineAuth: offlineAuth, OfflineData: offlineData,
        window: { location: { href: 'https://example.test/team/offline/login.html' }, addEventListener() {}, OfflineAuth: offlineAuth, OfflineData: offlineData, OfflineDataConfig: {} }
    });
    vm.runInContext(loginAuthSource, context);
    return { context, calls, alerts, nodes, submit: () => vm.runInContext('handleOfflineLogin({ preventDefault() {} })', context) };
}

test('connected offline login revokes a server-confirmed inactive account without using its cached password', async () => {
    const h = loginHarness({ fetcher: async (_, options) => options.method === 'POST'
        ? jsonResponse({ success: false, code: 'account_inactive', user_id: 42, message: 'Your account is inactive. Contact your administrator.' }, 403)
        : { ok: true, status: 200, text: async () => '<meta content="secure-token">' } });
    await h.submit();
    assert.deepEqual(h.calls.map(call => call.type), ['fetch', 'fetch', 'revoke']);
    assert.equal(h.calls.at(-1).id, 42);
    assert.equal(h.context.window.location.href, 'https://example.test/team/offline/login.html');
    assert.equal(h.alerts.length, 1); assert.equal(h.alerts[0].icon, 'error'); assert.match(h.alerts[0].text, /inactive/);
    assert.equal(h.nodes.signinButton.disabled, false);
});

test('reachable server rejections never fall back to a saved offline login', async () => {
    for (const stage of ['GET', 'POST']) {
        for (const status of [401, 403, 419, 422, 503]) {
            const h = loginHarness({ fetcher: async (_, options) => {
                if ((options.method || 'GET') === stage) return jsonResponse({ success: false, message: 'Rejected' }, status);
                return { ok: true, status: 200, text: async () => '<meta content="secure-token">' };
            } });
            await h.submit();
            assert.equal(h.calls.some(call => call.type === 'authenticate' || call.type === 'session' || call.type === 'revoke'), false, stage + ' ' + status);
            assert.equal(h.context.window.location.href, 'https://example.test/team/offline/login.html');
            assert.equal(h.alerts[0].icon, 'error');
        }
    }
});

test('connected sign-in submits a fresh CSRF token under the app subdirectory and prepares its current offline grant', async () => {
    for (const tokenField of ['meta', 'input']) {
        const h = loginHarness({ tokenField }); await h.submit();
        const requests = h.calls.filter(call => call.type === 'fetch');
        assert.equal(requests.length, 2);
        assert.ok(requests.every(call => call.url === 'https://example.test/team/login' && call.credentials === 'same-origin' && call.cache === 'no-store'));
        assert.equal(requests[1].method, 'POST');
        assert.equal(requests[1].body.get('_token'), 'secure-token');
        assert.equal(requests[1].body.get('email'), savedUser.email);
        assert.equal(requests[1].body.get('password'), 'example-password');
        assert.equal(requests[1].body.get('selected_role'), 'Dealer');
        const kinds = h.calls.map(call => call.type);
        assert.ok(kinds.indexOf('enroll') > kinds.indexOf('refresh'));
        assert.ok(kinds.indexOf('enroll') > kinds.indexOf('files'));
        assert.ok(kinds.indexOf('session') > kinds.indexOf('enroll'));
        assert.equal(kinds.includes('authenticate'), false);
        assert.equal(h.context.window.location.href, '/team/home');
        assert.equal(h.nodes.password.value, '');
        assert.equal(h.alerts[0].title, 'Signed in online');
    }
});

test('a genuinely offline connection still verifies the saved password before opening offline home', async () => {
    const h = loginHarness({ online: false }); await h.submit();
    assert.deepEqual(h.calls.map(call => call.type), ['authenticate', 'session']);
    assert.equal(h.calls[0].identifier, savedUser.email);
    assert.equal(h.calls[0].password, 'example-password');
    assert.equal(h.context.window.location.href, 'home.html');
    assert.equal(h.alerts[0].title, 'Signed in offline');
});

test('actual fetch failures during the CSRF or credential request allow verified offline fallback', async () => {
    for (const stage of ['GET', 'POST']) {
        const h = loginHarness({ fetcher: async (_, options) => {
            if ((options.method || 'GET') === stage) throw new TypeError('Network connection lost');
            return { ok: true, status: 200, text: async () => '<meta content="secure-token">' };
        } });
        await h.submit();
        assert.deepEqual(h.calls.slice(-2).map(call => call.type), ['authenticate', 'session']);
        assert.equal(h.context.window.location.href, 'home.html');
        assert.equal(h.alerts[0].title, 'Signed in offline');
    }
});

test('an inactive snapshot response during connected preparation prevents a successful session or redirect', async () => {
    const inactive = Object.assign(new Error('Your account is inactive. Contact your administrator.'), { code: 'account_inactive', httpStatus: 403 });
    const h = loginHarness({ data: { refresh: async () => { throw inactive; } } }); await h.submit();
    assert.equal(h.calls.some(call => ['authenticate', 'enroll', 'session'].includes(call.type)), false);
    assert.equal(h.context.window.location.href, 'https://example.test/team/offline/login.html');
    assert.equal(h.alerts.length, 1); assert.equal(h.alerts[0].icon, 'error'); assert.match(h.alerts[0].text, /inactive/);
});
