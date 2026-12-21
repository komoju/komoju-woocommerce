'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const React = require('react');
const { act, create } = require('react-test-renderer');

// These are component regression tests, not browser/3DS E2E tests. Execute the
// shipped script unchanged, with real React hooks and only host-boundary stubs.
const scriptPath = process.env.KOMOJU_CHECKOUT_SCRIPT || path.resolve(__dirname, '../../includes/js/komoju-checkout-blocks.js');
const checkoutScript = new vm.Script(readFileSync(scriptPath, 'utf8'), { filename: scriptPath });
const gateway = 'komoju_credit_card';
const initialSession = { id: 'session_initial', amount: 1000, currency: 'JPY' };

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
}

// Fields starts with session=null until its iframe reports readiness, and
// caches successful submit() tokens on the element. Updating an attribute must
// NOT clear that cache: only an actual React host-node remount can do so.
class FieldsNode {
    constructor(props, mountNumber) {
        this.sessionAttribute = props.session;
        this.style = {};
        this.session = null;
        this.mountNumber = mountNumber;
        this.token = undefined;
        this.submitCalls = 0;
        this.authorizationCalls = 0;
        this.nextSubmit = null;
        this.listeners = new Set();
        this.added = 0;
        this.removed = 0;
    }

    ready() {
        this.session = JSON.parse(this.sessionAttribute);
    }

    addEventListener(type, listener) {
        assert.equal(type, 'komoju-invalid');
        this.listeners.add(listener);
        this.added += 1;
    }

    removeEventListener(type, listener) {
        assert.equal(type, 'komoju-invalid');
        assert.ok(this.listeners.delete(listener), 'remove the exact registered listener');
        this.removed += 1;
    }

    invalid(message) {
        for (const listener of this.listeners) {
            listener({ detail: { errors: [{ message }] } });
        }
    }

    async submit() {
        this.submitCalls += 1;
        if (this.token) return JSON.parse(this.token);
        this.authorizationCalls += 1;
        const token = this.nextSubmit
            ? await this.nextSubmit(this)
            : { id: `token_${this.mountNumber}_${JSON.parse(this.sessionAttribute).id}` };
        if (token?.id) this.token = JSON.stringify(token);
        return token;
    }
}

async function mountCheckout(t, options = {}) {
    const name = options.gateway || gateway;
    const settings = {
        title: 'KOMOJU',
        description: 'Secure payment',
        inlineFields: true,
        session: JSON.stringify(initialSession),
        sessionRefreshUrl: '/?wc-ajax=komoju_fields_session',
        sessionRefreshNonce: 'refresh-nonce',
        komojuApi: 'https://komoju.example.test',
        publishableKey: 'test-publishable-key',
        paymentType: 'credit_card',
        locale: 'en',
        ...options.settings,
    };
    const methods = [];
    const nodes = [];
    const requests = [];
    const controllers = [];
    const handlers = new Set();
    const description = { style: { display: 'none' } };
    const eventRegistration = {
        onPaymentSetup(handler) {
            handlers.add(handler);
            return () => assert.ok(handlers.delete(handler), 'unsubscribe the registered payment handler');
        },
    };
    let mountedFields = null;
    // Model DOM mounting with React's commit lifecycle. The shipped component
    // looks up Fields via querySelector rather than attaching a React ref.
    function FieldsHost(props) {
        const node = React.useRef(null);
        if (!node.current) {
            node.current = new FieldsNode(props, nodes.length + 1);
            nodes.push(node.current);
        }
        node.current.sessionAttribute = props.session;
        React.useLayoutEffect(() => {
            mountedFields = node.current;
            node.current.isConnected = true;
            return () => {
                node.current.isConnected = false;
                if (mountedFields === node.current) mountedFields = null;
            };
        }, []);
        return React.createElement('komoju-fields', props);
    }
    const document = {
        getElementById: id => id === `${name}_description` ? description : null,
        querySelector: () => mountedFields,
    };
    const window = {
        komojuFieldsSession: { url: settings.sessionRefreshUrl, nonce: settings.sessionRefreshNonce },
        wp: {
            element: {
                ...React,
                createElement: (type, props, ...children) => React.createElement(
                    type === 'komoju-fields' ? FieldsHost : type, props, ...children
                ),
            },
            htmlEntities: { decodeEntities: value => value },
            i18n: { __: value => value },
        },
        wc: {
            wcSettings: {
                getSetting(key, fallback) {
                    if (key === 'paymentMethodData') return [{ id: name }];
                    if (key === `${name}_data`) return settings;
                    return fallback;
                },
            },
            wcBlocksRegistry: { registerPaymentMethod: method => methods.push(method) },
        },
    };
    class TestAbortController extends AbortController {
        constructor() {
            super();
            this.abortCalls = 0;
            controllers.push(this);
        }

        abort() {
            this.abortCalls += 1;
            if (!options.ineffectiveAbort) super.abort();
        }
    }
    const fetch = (url, init) => {
        const request = { url, init, ...deferred() };
        requests.push(request);
        // Intentionally do not reject on abort: a response can already be in
        // flight, so the component must independently reject obsolete results.
        return request.promise;
    };
    checkoutScript.runInNewContext({ window, document, fetch, URLSearchParams, AbortController: TestAbortController });
    assert.equal(methods.length, 1);
    let props = {
        activePaymentMethod: name,
        emitResponse: { responseTypes: { SUCCESS: 'success', ERROR: 'error' } },
        eventRegistration,
        billing: { cartTotal: { value: 1000 }, currency: { code: 'JPY' } },
        checkoutStatus: { isCalculating: false },
        ...options.props,
    };
    let renderer;
    await act(async () => {
        renderer = create(React.cloneElement(methods[0].content, props));
    });
    let unmounted = false;
    const harness = {
        nodes, requests, controllers, handlers, description, settings,
        get fields() { return nodes.at(-1); },
        async update(overrides) {
            props = { ...props, ...overrides };
            await act(async () => renderer.update(React.cloneElement(methods[0].content, props)));
            syncAttributes();
        },
        async totals(amount, currency = props.billing.currency.code, calculating = false) {
            await this.update({
                billing: { ...props.billing, cartTotal: { value: amount }, currency: { code: currency } },
                checkoutStatus: { isCalculating: calculating },
            });
        },
        async pay() {
            let result;
            await act(async () => { result = await paymentHandler()(); });
            syncAttributes();
            return result;
        },
        beginPayment() {
            let promise;
            act(() => { promise = paymentHandler()(); });
            return promise;
        },
        async respond(index, session, response = {}) {
            assert.ok(requests[index], `refresh request ${index} exists`);
            await act(async () => {
                requests[index].resolve({
                    ok: true,
                    json: async () => ({ success: true, data: session }),
                    ...response,
                });
            });
            syncAttributes();
        },
        async rejectRequest(index) {
            await act(async () => requests[index].reject(new TypeError('Network unavailable')));
        },
        unmount() {
            if (!unmounted) {
                act(() => renderer.unmount());
                unmounted = true;
            }
        },
    };
    function paymentHandler() {
        assert.equal(handlers.size, 1, 'exactly one active payment setup subscription');
        return [...handlers][0];
    }
    function syncAttributes() {
        const elements = renderer.root.findAllByType('komoju-fields');
        assert.ok(elements.length <= 1);
        if (elements.length) harness.fields.sessionAttribute = elements[0].props.session;
    }
    t.after(() => {
        harness.unmount();
        assert.equal(handlers.size, 0, 'payment setup subscriptions cleaned up');
        assert.equal(description.style.display, 'none');
        for (const node of nodes) {
            assert.equal(node.listeners.size, 0, 'Fields validation listeners cleaned up');
            assert.equal(node.added, node.removed);
        }
    });
    if (options.ready !== false && harness.fields) harness.fields.ready();
    return harness;
}

function expectError(result, message) {
    assert.equal(result?.type, 'error', 'must not report successful payment');
    assert.equal(typeof result.message, 'string');
    assert.ok(result.message.length > 0);
    if (message) assert.equal(result.message, message);
    assert.equal(result.meta, undefined, 'error must not expose a stale payment token');
}

function expectSuccess(result, fields) {
    assert.deepEqual(JSON.parse(JSON.stringify(result)), {
        type: 'success',
        meta: {
            paymentMethodData: {
                komoju_payment_token: JSON.parse(fields.token).id,
                komoju_fields_session_id: fields.session.id,
            },
        },
    });
}

function expectRefresh(request, settings) {
    assert.equal(request.url, settings.sessionRefreshUrl);
    assert.equal(request.init.method, 'POST');
    assert.equal(request.init.credentials, 'same-origin');
    assert.ok(request.init.signal instanceof AbortSignal);
    const body = new URLSearchParams(request.init.body);
    assert.deepEqual([...body.entries()].sort(), [
        ['nonce', settings.sessionRefreshNonce],
        ['payment_method', gateway],
    ]);
    assert.equal(body.has('amount'), false, 'amount is determined server-side');
    assert.equal(body.has('currency'), false, 'currency is determined server-side');
    assert.equal(new URL(request.url, 'https://shop.example.test').searchParams.has('amount'), false);
    assert.equal(new URL(request.url, 'https://shop.example.test').searchParams.has('currency'), false);
}

async function completePayment(pending, authorization, token) {
    let result;
    await act(async () => {
        authorization.resolve(token);
        result = await pending;
    });
    return result;
}

test('unchanged totals preserve Fields and return its cached token plus session ID without fetching', async t => {
    const h = await mountCheckout(t);
    const fields = h.fields;
    const first = await h.pay();
    expectSuccess(first, fields);
    await h.totals(1000);
    const second = await h.pay();
    expectSuccess(second, fields);
    assert.deepEqual(second, first);
    assert.equal(h.fields, fields);
    assert.equal(h.nodes.length, 1);
    assert.equal(h.requests.length, 0);
    assert.equal(fields.submitCalls, 2);
    assert.equal(fields.authorizationCalls, 1, 'the stub models Fields token caching');
});

for (const [scenario, amount] of [['shipping increase', 1250], ['coupon decrease', 750]]) {
    test(`${scenario} refreshes server-side and remounts Fields instead of reusing a cached token`, async t => {
        const h = await mountCheckout(t);
        const original = h.fields;
        await h.pay();
        const oldToken = original.token;
        await h.totals(amount);
        assert.equal(h.requests.length, 1);
        expectRefresh(h.requests[0], h.settings);
        expectError(await h.pay());
        assert.equal(original.submitCalls, 1, 'pending refresh must not submit old Fields');
        await h.respond(0, { id: 'session_updated', amount, currency: 'JPY' });
        assert.equal(h.nodes.length, 2);
        assert.notEqual(h.fields, original);
        assert.equal(h.fields.token, undefined);
        expectError(await h.pay());
        assert.equal(h.fields.submitCalls, 0, 'fresh Fields is not ready just because it is mounted');
        h.fields.ready();
        expectSuccess(await h.pay(), h.fields);
        assert.equal(h.fields.session.id, 'session_updated');
        assert.notEqual(h.fields.token, oldToken);
        assert.equal(h.requests.length, 1);
    });
}

test('calculating totals block payment and defer refresh until calculation finishes', async t => {
    const h = await mountCheckout(t);
    await h.totals(1000, 'JPY', true);
    expectError(await h.pay());
    await h.totals(1250, 'JPY', true);
    expectError(await h.pay());
    assert.equal(h.requests.length, 0);
    assert.equal(h.fields.submitCalls, 0);
    await h.totals(1250);
    assert.equal(h.requests.length, 1);
    expectError(await h.pay());
    await h.respond(0, { id: 'session_calculated', amount: 1250, currency: 'JPY' });
    h.fields.ready();
    expectSuccess(await h.pay(), h.fields);
});

test('missing checkout calculation status fails closed', async t => {
    const h = await mountCheckout(t, { props: { checkoutStatus: undefined } });
    expectError(await h.pay());
    assert.equal(h.fields.submitCalls, 0);
    await h.update({ checkoutStatus: { isCalculating: false } });
    expectSuccess(await h.pay(), h.fields);
    assert.equal(h.requests.length, 0);
});

test('Fields without a ready matching session cannot submit', async t => {
    const h = await mountCheckout(t, { ready: false });
    expectError(await h.pay());
    h.fields.session = { ...initialSession, id: 'session_wrong' };
    expectError(await h.pay());
    assert.equal(h.fields.submitCalls, 0);
    h.fields.ready();
    expectSuccess(await h.pay(), h.fields);
});

test('an element not yet upgraded to Fields cannot submit', async t => {
    const h = await mountCheckout(t);
    h.fields.submit = undefined;
    expectError(await h.pay());
    assert.equal(h.fields.added, 0);
});

for (const lateResult of ['success', 'HTTP error', 'invalid JSON']) {
    test(`out-of-order ${lateResult} is ignored even when AbortController is ineffective`, async t => {
        const h = await mountCheckout(t, { ineffectiveAbort: true });
        await h.totals(1250);
        await h.totals(1500);
        assert.equal(h.requests.length, 2);
        assert.equal(h.controllers[0].abortCalls, 1);
        assert.equal(h.requests[0].init.signal.aborted, false);
        await h.respond(1, { id: 'session_latest', amount: 1500, currency: 'JPY' });
        h.fields.ready();
        const newest = h.fields;
        const result = await h.pay();
        expectSuccess(result, newest);
        const response = lateResult === 'HTTP error' ? { ok: false }
            : lateResult === 'invalid JSON' ? { json: async () => { throw new SyntaxError('Invalid JSON'); } }
                : {};
        await h.respond(0, { id: 'session_obsolete', amount: 1250, currency: 'JPY' }, response);
        assert.equal(h.fields, newest);
        assert.equal(h.nodes.length, 2);
        assert.deepEqual(await h.pay(), result);
    });
}

const failedRefreshes = [
    ['HTTP failure', { ok: false }],
    ['invalid JSON', { json: async () => { throw new SyntaxError('Invalid JSON'); } }],
    ['unsuccessful response', { json: async () => ({ success: false }) }],
    ['missing session ID', { json: async () => ({ success: true, data: { amount: 1250, currency: 'JPY' } }) }],
    ['mismatched amount', { json: async () => ({ success: true, data: { id: 'wrong', amount: 1249, currency: 'JPY' } }) }],
    ['mismatched currency', { json: async () => ({ success: true, data: { id: 'wrong', amount: 1250, currency: 'USD' } }) }],
    ['network failure', null],
];
for (const [failure, response] of failedRefreshes) {
    test(`${failure} during refresh never pays with the previous cached token`, async t => {
        const h = await mountCheckout(t);
        const original = h.fields;
        await h.pay();
        await h.totals(1250);
        if (response) await h.respond(0, null, response);
        else await h.rejectRequest(0);
        expectError(await h.pay());
        expectError(await h.pay());
        assert.equal(original.submitCalls, 1);
        assert.equal(h.nodes.length, 1);
        assert.equal(h.requests.length, 1);
    });
}

test('changing currency with the same amount requires a new session and Fields element', async t => {
    const h = await mountCheckout(t);
    const original = h.fields;
    await h.pay();
    await h.totals(1000, 'USD');
    assert.equal(h.requests.length, 1);
    expectRefresh(h.requests[0], h.settings);
    expectError(await h.pay());
    await h.respond(0, { id: 'session_usd', amount: 1000, currency: 'USD' });
    assert.notEqual(h.fields, original);
    h.fields.ready();
    expectSuccess(await h.pay(), h.fields);
    assert.equal(h.fields.session.currency, 'USD');
    assert.equal(original.submitCalls, 1);
});

test('a 3DS response for the old total cannot succeed after a refreshed session is mounted', async t => {
    const h = await mountCheckout(t);
    const oldFields = h.fields;
    const authorization = deferred();
    oldFields.nextSubmit = () => authorization.promise;
    const pending = h.beginPayment();
    assert.equal(oldFields.listeners.size, 1);
    await h.totals(1250);
    await h.respond(0, { id: 'session_after_shipping', amount: 1250, currency: 'JPY' });
    h.fields.ready();
    expectError(await completePayment(pending, authorization, { id: 'old_3ds_token' }));
    assert.equal(oldFields.listeners.size, 0);
    assert.notEqual(h.fields, oldFields);
    h.fields.ready();
    const result = await h.pay();
    expectSuccess(result, h.fields);
    assert.equal(result.meta.paymentMethodData.komoju_fields_session_id, 'session_after_shipping');
    assert.notEqual(result.meta.paymentMethodData.komoju_payment_token, 'old_3ds_token');
});

for (const returnToGateway of [false, true]) {
    test(`changing gateways during 3DS rejects the old token${returnToGateway ? ' even after switching back' : ''}`, async t => {
        const h = await mountCheckout(t);
        const oldFields = h.fields;
        const authorization = deferred();
        oldFields.nextSubmit = () => authorization.promise;
        const pending = h.beginPayment();
        await h.update({ activePaymentMethod: 'another_gateway' });
        assert.equal(h.handlers.size, 0);
        if (returnToGateway) await h.update({ activePaymentMethod: gateway });
        expectError(await completePayment(pending, authorization, { id: 'old_gateway_token' }));
        assert.equal(oldFields.listeners.size, 0);
        if (!returnToGateway) await h.update({ activePaymentMethod: gateway });
        assert.notEqual(h.fields, oldFields);
        h.fields.ready();
        const result = await h.pay();
        expectSuccess(result, h.fields);
        assert.notEqual(result.meta.paymentMethodData.komoju_payment_token, 'old_gateway_token');
        assert.equal(h.requests.length, 0);
    });
}

test('a rapid total change back to the original value invalidates the in-flight 3DS authorization', async t => {
    const h = await mountCheckout(t, { ineffectiveAbort: true });
    const original = h.fields;
    const authorization = deferred();
    original.nextSubmit = () => authorization.promise;
    const pending = h.beginPayment();
    await h.totals(1250);
    await h.totals(1000);
    assert.equal(h.requests.length, 1);
    expectError(await completePayment(pending, authorization, { id: 'round_trip_stale_token' }));
    assert.notEqual(h.fields, original, 'discard the element that cached the obsolete authorization');
    assert.equal(original.listeners.size, 0);
    await h.respond(0, { id: 'late_shipping_session', amount: 1250, currency: 'JPY' });
    h.fields.ready();
    assert.equal(h.fields.session.id, initialSession.id);
    const result = await h.pay();
    expectSuccess(result, h.fields);
    assert.notEqual(result.meta.paymentMethodData.komoju_payment_token, 'round_trip_stale_token');
});

for (const [name, settings] of [[gateway, { inlineFields: false }], ['komoju_paypay', { inlineFields: true }]]) {
    test(`non-inline ${name} path keeps its existing no-token setup behavior`, async t => {
        const h = await mountCheckout(t, { gateway: name, settings });
        assert.equal(await h.pay(), undefined);
        await h.totals(1250, 'USD', true);
        assert.equal(await h.pay(), undefined);
        await h.totals(750, 'USD');
        assert.equal(await h.pay(), undefined);
        assert.equal(h.fields?.submitCalls || 0, 0);
        assert.equal(h.requests.length, 0);
    });
}

const submissionFailures = [
    ['validation event without a token', fields => { fields.invalid('Invalid card number'); }, 'Invalid card number'],
    ['structured rejection', () => { throw { detail: { errors: [{ message: '3DS failed' }] } }; }, '3DS failed'],
    ['ordinary rejection', () => { throw new Error('Transport failed'); }],
    ['undefined token', () => undefined],
    ['null token', () => null],
    ['token without an ID', () => ({})],
];
for (const [failure, submit, message] of submissionFailures) {
    test(`${failure} returns an error and removes its validation event listener`, async t => {
        const h = await mountCheckout(t);
        h.fields.nextSubmit = submit;
        expectError(await h.pay(), message);
        assert.equal(h.fields.listeners.size, 0);
        assert.equal(h.fields.added, 1);
        assert.equal(h.fields.removed, 1);
        h.fields.nextSubmit = null;
        expectSuccess(await h.pay(), h.fields);
        assert.equal(h.fields.listeners.size, 0);
        assert.equal(h.fields.added, 2);
        assert.equal(h.fields.removed, 2);
    });
}

test('unmount unsubscribes payment setup and aborts a pending refresh', async t => {
    const h = await mountCheckout(t);
    await h.totals(1250);
    assert.equal(h.requests.length, 1);
    h.unmount();
    assert.equal(h.handlers.size, 0);
    assert.equal(h.controllers[0].abortCalls, 1);
    assert.equal(h.requests[0].init.signal.aborted, true);
    // Resolve after unmount without going through the renderer-based helper.
    await act(async () => h.requests[0].resolve({
        ok: true,
        json: async () => ({ success: true, data: { id: 'late', amount: 1250, currency: 'JPY' } }),
    }));
    assert.equal(h.nodes.length, 1);
});
