import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import test from 'node:test';
import { webcrypto } from 'node:crypto';

const source = await readFile(new URL('../../resources/js/storefront.js', import.meta.url), 'utf8');
const checkout = source.slice(source.indexOf('const initCheckout ='), source.indexOf("document.addEventListener('click'"));
const key = 'masa-y-mana-online-request-v1';
const ok = (data) => ({ ok: true, status: 200, json: async () => data });

test('distinct configurations of one variant reach checkout without browser prices', async () => {
    const ui = setup(new Map(), [ok({ code: 'fake', total: '104.00' })]);
    ui.context.cart = [
        { variantUlid: 'pizza', quantity: 1, price: '0.01', configuration: { pizzas: [{ sections: [{ variant: 'a' }] }] } },
        { variantUlid: 'pizza', quantity: 1, price: '0.01', configuration: { pizzas: [{ sections: [{ variant: 'b' }], toppings: ['extra'] }] } },
    ];
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.calls[0].body.items.length, 2);
    assert.equal(ui.calls[0].body.items[0].configuration.pizzas[0].sections[0].variant, 'a');
    assert.equal(ui.calls[0].body.items[1].configuration.pizzas[0].toppings[0], 'extra');
    assert.equal(ui.calls[0].body.items[0].price, undefined);
});

function setup(saved = new Map(), initialResponses = [], preparation = false, options = {}) {
    const windowEvents = {};
    const form = { action: '/store', dataset: { demo: 'false', resolveUrl: '/resolve' }, addEventListener(event, fn) { this[event] = fn; }, reportValidity: () => true };
    if (preparation) Object.assign(form.dataset, { preparationEnabled: 'true', preparationUrl: '/prepare', preparationResolveUrl: '/prepare/resolve', preparationCancelUrl: '/prepare/cancel' });
    Object.assign(form.dataset, options);
    const restoredFields = Object.fromEntries(['customer_name', 'customer_phone', 'address', 'reference', 'notes'].map((name) => [name, { value: '' }]));
    const restoredMode = { checked: false }, restoredDelivery = { hidden: true };
    form.elements = { namedItem: (name) => restoredFields[name] };
    form.querySelector = (selector) => selector === '[data-delivery-fields]' ? restoredDelivery : selector.includes('fulfillment') ? restoredMode : null;
    const submit = { disabled: false, textContent: '', dataset: {}, addEventListener() {} };
    const error = { hidden: true, textContent: '' };
    const confirmation = { hidden: true, textContent: '' };
    const qr = { hidden: true }, qrStatus = { textContent: '' }, qrImage = { hidden: true, src: '' }, qrCheck = { hidden: true, dataset: { statusUrl: '/qr/status' }, addEventListener(event, fn) { this[event] = fn; } };
    const restoredAmount = { textContent: '' }, restoredDetail = { textContent: '' }, restoredShipping = { textContent: '' }, restoredTotal = { textContent: '' };
    const success = { hidden: true, focus() {} }, grid = { hidden: false }, order = {}, amount = {}, mode = {}, download = { hidden: true }, remaining = {};
    const close = { addEventListener(event, fn) { this[event] = fn; }, focus() {} }, reopen = { hidden: true, addEventListener(event, fn) { this[event] = fn; }, focus() {} };
    const elements = { '[data-online-qr-amount]': restoredAmount, '[data-online-qr-order]': restoredDetail, '[data-delivery-summary]': restoredShipping, '[data-order-summary]': restoredTotal, '[data-checkout-form]': form, '[data-submit-order]': submit, '[data-form-errors]': error, '[data-demo-confirmation]': confirmation, '[data-online-qr]': qr, '[data-online-qr-status]': qrStatus, '[data-online-qr-image]': qrImage, '[data-online-qr-check]': qrCheck, '[data-online-qr-close]': close, '[data-online-qr-reopen]': reopen, '[data-payment-success]': success, '.checkout-grid': grid, '[data-payment-order]': order, '[data-payment-amount]': amount, '[data-payment-fulfillment]': mode, '[data-online-qr-download]': download, '[data-online-qr-time]': remaining, 'meta[name="csrf-token"]': { content: 'csrf' } };
    const responses = [...initialResponses], calls = [];
    let notifyFirstCall;
    const firstCall = new Promise((resolve) => { notifyFirstCall = resolve; });
    let nextKey = 0;
    let cleared = 0;
    let poll, bankPoll;
    const session = new Map(), navigations = [];
    const context = {
        setTimeout: (fn, delay) => options.fakePolling && delay === 5000 ? (poll = fn, { unref() {} }) : options.fakePolling && delay === 15000 ? (bankPoll = fn, { unref() {} }) : setTimeout(fn, delay), clearTimeout,
        window: { addEventListener: (name, fn) => { windowEvents[name] = fn; }, location: { assign: (url) => navigations.push(url) } },
        sessionStorage: { getItem: (name) => session.get(name) ?? null, setItem: (name, value) => session.set(name, value) },
        PREPARATION_KEY: 'masa-y-mana-delivery-preparation-v1',
        document: { querySelector: (selector) => elements[selector] },
        cart: [{ variantUlid: 'variant', quantity: 2, price: '0.01' }],
        localStorage: { getItem: (name) => saved.get(name) ?? null, setItem: (name, value) => saved.set(name, value), removeItem: (name) => saved.delete(name) },
        saveCart() { cleared++; }, toast() {}, crypto: { subtle: webcrypto.subtle, randomUUID: () => nextKey++ ? 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' : 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' }, TextEncoder,
        ...(preparation ? { initDelivery: () => ({ payload: () => options.pickup ? ({ fulfillment: 'pickup' }) : ({ fulfillment: 'delivery', address: 'Calle', reference: 'Porton', latitude: -17.37, longitude: -66.17, location_confirmed: true, quote_coverage: 'free', quote_token: 'signed-quote' }) }) } : {}),
        FormData: class { get(name) { return { customer_name: 'Cliente', customer_phone: '70000000', notes: '' }[name]; } },
        fetch: async (url, options) => { calls.push({ url, body: JSON.parse(options.body) }); notifyFirstCall(); const response = responses.shift(); if (response instanceof Error) throw response; return response; },
    };
    runInNewContext(`${checkout}\ninitCheckout();`, context);
    return { restoredFields, restoredMode, restoredDelivery, restoredAmount, restoredDetail, restoredShipping, restoredTotal, form, submit, error, confirmation, qr, qrStatus, qrImage, qrCheck, close, reopen, success, grid, order, amount, mode, download, remaining, poll: () => poll(), bankPoll: () => bankPoll(), saved, responses, calls, firstCall, context, windowEvents, session, navigations, cleared: () => cleared };
}

test('paid POS order closes the QR and redirects without exposing its key in the URL', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true,
    { fakePolling: true, onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr', confirmationUrl: '/confirmation' });
    await ui.form.submit({ preventDefault() {} });
    ui.responses.push(ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '24.00', fulfillment: 'pickup' }));
    await ui.poll();
    assert.equal(ui.qr.hidden, true);
    assert.deepEqual(ui.navigations, ['/confirmation']);
    assert.equal(ui.session.get('masa-y-mana-confirmation-key'), 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    assert.equal(ui.cleared(), 1);
});

test('confirmation page renders only the server-verified order', async () => {
    const fields = Object.fromEntries(['status', 'order', 'amount', 'mode', 'next'].map((name) => [`[data-final-${name}]`, { textContent: '' }]));
    const lines = [];
    fields['[data-final-items]'] = { appendChild: (line) => lines.push(line.textContent) };
    const page = { dataset: { statusUrl: '/qr/status' }, querySelector: (name) => fields[name] };
    const context = {
        document: { querySelector: (name) => name === '[data-final-confirmation]' ? page : { content: 'csrf' }, createElement: () => ({ textContent: '' }) },
        sessionStorage: { getItem: () => 'previous-key' },
        fetch: async () => ok({ status: 'paid', order_number: '#000042', amount: '50.00', fulfillment: 'delivery', items: [{ quantity: 1, product_name: 'Pizza', variant_name: 'Grande', subtotal: '40.00' }] }),
    };
    runInNewContext(`${checkout}\ninitPaymentConfirmation();`, context);
    await new Promise((resolve) => setImmediate(resolve));
    assert.match(fields['[data-final-order]'].textContent, /#000042/);
    assert.match(fields['[data-final-amount]'].textContent, /50.00/);
    assert.match(fields['[data-final-mode]'].textContent, /Delivery/);
    assert.match(fields['[data-final-next]'].textContent, /dirección/);
    assert.deepEqual(lines, ['1 × Pizza (Grande) · Bs 40.00']);
});

test('closing and reopening the modal preserves the outstanding payment', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true, { fakePolling: true });
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} }); ui.close.click();
    assert.equal(ui.qr.hidden, true); assert.equal(ui.reopen.hidden, false); assert.equal(ui.submit.hidden, true);
    ui.reopen.click(); assert.equal(ui.qr.hidden, false); assert.equal(ui.calls.length, 3);
});

test('reload recovers a confirmed payment without issuing a new QR', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', qrRequested: true, qrExpires: '2099-01-01T00:00:00Z' })]]);
    const ui = setup(saved, [ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '24.00', fulfillment: 'pickup' })], true);
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.success.hidden, false); assert.equal(ui.submit.hidden, true); assert.equal(ui.calls.length, 1); assert.equal(ui.calls[0].url, '/qr/status');
});

test('pickup prepares an online QR without a delivery quote or coordinates', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true, { pickup: true, fakePolling: true });
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls[0].body.fulfillment, 'pickup');
    assert.equal(ui.calls[0].body.latitude, undefined); assert.equal(ui.calls[0].body.quote_token, undefined);
    assert.equal(ui.qr.hidden, false); assert.equal(ui.submit.hidden, true);
});

test('opens the payment modal while QR generation is in progress', async () => {
    let finish;
    const qrResponse = new Promise((resolve) => { finish = resolve; });
    const ui = setup(new Map(), [ok({ created: true, ready: true, total: '50.00' }), ok({ ready: true }), qrResponse], true,
        { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr', fakePolling: true });
    const submit = ui.form.submit({ preventDefault() {} });
    while (!ui.calls.some((call) => call.url === '/prepare/qr')) await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.qr.hidden, false);
    assert.equal(ui.qrImage.hidden, true);
    assert.match(ui.qrStatus.textContent, /Generando/);
    finish(ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '50.00', expires_at: '2099-01-01T00:00:00Z' }));
    await submit;
    assert.equal(ui.qrImage.hidden, false);
});

test('automatic status polling confirms the matching order and clears its cart once', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true, { fakePolling: true });
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.qr.hidden, false); assert.equal(ui.submit.hidden, true); assert.equal(ui.download.hidden, false);
    assert.match(ui.remaining.textContent, /Vigente:/);
    ui.responses.push(ok({ status: 'pending' })); await ui.poll();
    assert.equal(ui.qrCheck.hidden, true); assert.equal(ui.cleared(), 0);
    ui.responses.push(ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '24.00', fulfillment: 'delivery' }));
    await ui.poll();
    assert.equal(ui.qr.hidden, true); assert.equal(ui.success.hidden, false); assert.equal(ui.grid.hidden, true);
    assert.match(ui.order.textContent, /#000042/); assert.match(ui.amount.textContent, /24.00/); assert.match(ui.mode.textContent, /Delivery/);
    assert.equal(ui.cleared(), 1);
});

test('automatic status failure offers manual verification without clearing the cart', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true, { fakePolling: true });
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} }); ui.responses.push(new Error('offline')); await ui.poll();
    assert.equal(ui.qrCheck.hidden, false); assert.match(ui.qrStatus.textContent, /no pagues otra vez/); assert.equal(ui.cleared(), 0);
});

test('confirmed payment does not erase a cart changed after preparation', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true, { fakePolling: true });
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    ui.context.cart = [{ variantUlid: 'different', quantity: 1, price: '5.00' }];
    ui.responses.push(ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '24.00', fulfillment: 'delivery' }));
    await ui.poll(); assert.equal(ui.cleared(), 0); assert.equal(ui.context.cart[0].variantUlid, 'different');
});

test('manual and automatic status checks do not overlap', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true, { fakePolling: true });
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    let finish; ui.responses.push({ ok: true, json: () => new Promise((resolve) => { finish = resolve; }) });
    const check = ui.poll(); await Promise.resolve(); await ui.qrCheck.click();
    assert.equal(ui.calls.filter((call) => call.url === '/qr/status').length, 1);
    finish({ status: 'pending' }); await check;
});

test('recovers the earlier QR identity without browser storage and blocks a new checkout', async () => {
    const saved = new Map();
    const ui = setup(saved, [ok({ found: true, idempotency_key: 'previous-key', bank_review: true })], true,
        { identityRecoverUrl: '/identity', onlineQrEnabled: 'true' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(JSON.parse(saved.get('masa-y-mana-delivery-preparation-v1')).key, 'previous-key');
    assert.equal(ui.qr.hidden, false);
    assert.equal(ui.qrCheck.hidden, false);
    assert.equal(ui.qrImage.hidden, true);
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/identity', '/qr/status']);
    assert.equal(ui.error.hidden, false);
});

test('identity recovery preserves an issued QR across a second reload', async () => {
    const saved = new Map();
    const pending = { status: 'pending', qr_image: 'data:image/png;base64,AAAA', expires_at: '2099-01-01T00:00:00Z', amount: '24.00', subtotal: '24.00', delivery_amount: '0.00', fulfillment: 'pickup', items: [] };
    const ui = setup(saved, [ok({ found: true, idempotency_key: 'previous-key', bank_review: true }), ok(pending)], true,
        { identityRecoverUrl: '/identity', onlineQrEnabled: 'true', fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.qrImage.src, pending.qr_image);
    assert.equal(JSON.parse(saved.get('masa-y-mana-delivery-preparation-v1')).qrRequested, true);
    const reload = setup(saved, [ok(pending)], true, { onlineQrEnabled: 'true', fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(reload.calls.map((call) => call.url), ['/qr/status']);
    assert.equal(reload.qrImage.src, pending.qr_image);
    assert.equal(reload.submit.hidden, true);
});

test('an issued QR remains recoverable after the cart marked its local attempt dirty', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', qrRequested: true, dirty: true })]]);
    const ui = setup(saved, [ok({ status: 'review' })], true, { onlineQrEnabled: 'true' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(ui.calls.map((call) => call.url), ['/qr/status']);
    assert.equal(ui.qr.hidden, false);
    assert.equal(ui.qrCheck.hidden, false);
    assert.equal(ui.submit.hidden, true);
});

test('recovers a preparation through the authenticated identity when storage is empty', async () => {
    const saved = new Map();
    const ui = setup(saved, [ok({ found: true, idempotency_key: 'previous-key', bank_review: false }),
        ok({ created: true, ready: true, total: '24.00' })], true, { identityRecoverUrl: '/identity' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(ui.calls.map((call) => call.url), ['/identity', '/prepare/resolve']);
    assert.equal(ui.calls[1].body.idempotency_key, 'previous-key');
    assert.equal(ui.confirmation.hidden, false);
});

test('a stopped online channel recovers the existing QR without browser storage', async () => {
    const ui = setup(new Map(), [ok({ found: true, idempotency_key: 'previous-key', bank_review: true })], false,
        { identityRecoverUrl: '/identity', identityRecoveryAvailable: 'true', onlineQrEnabled: 'false', preparationEnabled: 'false' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.qr.hidden, false);
    assert.equal(ui.qrCheck.hidden, false);
    assert.equal(JSON.parse(ui.saved.get('masa-y-mana-delivery-preparation-v1')).key, 'previous-key');
});

test('a stopped online channel retains the previous QR status check after reload', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', qrRequested: true })]]);
    const ui = setup(saved, [ok({ status: 'paid', code: 'WEB-000001', amount: '24.00', fulfillment: 'pickup' })], false, { onlineQrEnabled: 'false', preparationEnabled: 'false' });
    assert.equal(ui.qr.hidden, false);
    assert.equal(ui.qrCheck.hidden, false);
    await ui.qrCheck.click();
    assert.equal(ui.qrStatus.textContent, 'Pago confirmado');
    assert.deepEqual(ui.calls.map((call) => call.url), ['/qr/status']);
});

test('a preparation without a QR does not open a payment modal after reload', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' })]]);
    const ui = setup(saved, [ok({ created: true, ready: true, total: '24.00' })], true, { onlineQrEnabled: 'false' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.qr.hidden, true);
    assert.match(ui.confirmation.textContent, /pago online no está disponible/);
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare/resolve']);
});

test('a lost cancellation response is recovered only when the server confirms cancellation', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, total: '24.00' })], true);
    await ui.form.submit({ preventDefault() {} });
    ui.responses.push(ok({ created: true, ready: true }), new Error('connection lost'), ok({ created: true, ready: false, cancelled: true }));
    ui.form['storefront:location-changed']();
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/resolve', '/prepare/cancel', '/prepare/resolve']);
    assert.equal(ui.saved.has('masa-y-mana-delivery-preparation-v1'), false);
    assert.equal(ui.error.hidden, true);
});

test('delivery preparation keeps its identity and cart after a lost response', async () => {
    const saved = new Map();
    const ui = setup(saved, [new Error('offline'), new Error('offline')], true);
    await ui.form.submit({ preventDefault() {} });
    const attempt = JSON.parse(saved.get('masa-y-mana-delivery-preparation-v1'));
    assert.equal(attempt.key, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    assert.doesNotMatch(JSON.stringify(attempt), /Cliente|Calle|70000000/);
    assert.equal(ui.cleared(), 0);
    const reloaded = setup(saved, [ok({ created: true, ready: true, subtotal: '24.00' })], true);
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(reloaded.calls[0].url, '/prepare/resolve');
    assert.equal(reloaded.cleared(), 0);
    assert.match(reloaded.confirmation.textContent, /No se ha realizado ningún pago/);
});

test('changed cart cancels a recovered preparation before creating another', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' })], true);
    await ui.form.submit({ preventDefault() {} });
    ui.context.cart[0].quantity = 3;
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), ok({ cancelled: true }), ok({ created: true, ready: true, subtotal: '36.00' }));
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/resolve', '/prepare/cancel', '/prepare']);
    assert.notEqual(ui.calls[0].body.idempotency_key, ui.calls[3].body.idempotency_key);
    assert.equal(ui.cleared(), 0);
});

test('moving the map cancels the previous preparation and retains the cart', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' })], true);
    await ui.form.submit({ preventDefault() {} });
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), ok({ cancelled: true }));
    ui.form['storefront:location-changed']();
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/resolve', '/prepare/cancel']);
    assert.equal(ui.saved.has('masa-y-mana-delivery-preparation-v1'), false);
    assert.equal(ui.cleared(), 0);
});

test('double click sends only one preparation request', { timeout: 2000 }, async () => {
    const ui = setup(new Map(), [], true);
    let complete;
    ui.responses.push(new Promise((resolve) => { complete = resolve; }));
    const first = ui.form.submit({ preventDefault() {} });
    await ui.form.submit({ preventDefault() {} });
    await ui.firstCall;
    assert.equal(ui.calls.length, 1);
    complete(ok({ created: true, ready: true, subtotal: '24.00' }));
    await first;
    assert.equal(ui.cleared(), 0);
});

test('online order uses the same preparation key and retries without replacing it', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true })], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order' });
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/order']);
    assert.equal(ui.calls[0].body.idempotency_key, ui.calls[1].body.idempotency_key);
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }));
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/order', '/prepare/resolve', '/prepare/order']);
    assert.equal(ui.calls[1].body.idempotency_key, ui.calls[3].body.idempotency_key);
    assert.equal(ui.cleared(), 0);
});

test('online order failure does not show the preparation as a completed operation', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), new Error('offline')], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.confirmation.hidden, true);
    assert.equal(ui.error.hidden, false);
    assert.equal(ui.saved.has('masa-y-mana-delivery-preparation-v1'), true);
    assert.equal(ui.cleared(), 0);
});

test('online checkout displays the generated QR and waits for bank confirmation', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.qr.hidden, false);
    assert.equal(ui.qrImage.src, 'data:image/png;base64,AAAA');
    assert.equal(ui.qrImage.hidden, false);
    assert.match(ui.qrStatus.textContent, /Esperando confirmación bancaria/);
    ui.responses.push(ok({ status: 'paid', code: 'WEB-000001', amount: '24.00', fulfillment: 'pickup' }));
    await ui.qrCheck.click();
    assert.equal(ui.qrStatus.textContent, 'Pago confirmado');
    assert.equal(ui.cleared(), 1);
});

test('editing after QR preserves the issued payment and blocks a new operation', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.qrImage.hidden, false);
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), { ok: false, status: 409, json: async () => ({ message: 'requires review' }) });
    ui.form['storefront:location-changed']();
    assert.equal(ui.qrImage.hidden, false);
    assert.match(ui.error.textContent, /puede seguir vigente/);
    await new Promise((resolve) => setImmediate(resolve));
    const count = ui.calls.length;
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, count);
    assert.notEqual(JSON.parse(ui.saved.get('masa-y-mana-delivery-preparation-v1')).dirty, true);
    assert.equal(ui.calls.filter((call) => call.url === '/prepare/cancel').length, 0);
});

test('a late QR response after a location change is never displayed', async () => {
    let finishQr;
    const delayed = new Promise((resolve) => { finishQr = resolve; });
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }), delayed], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    const submit = ui.form.submit({ preventDefault() {} });
    while (!ui.calls.some((call) => call.url === '/prepare/qr')) await new Promise((resolve) => setImmediate(resolve));
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), { ok: false, status: 409, json: async () => ({ message: 'requires review' }) });
    ui.form['storefront:location-changed']();
    finishQr(ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' }));
    await submit;
    assert.equal(ui.qrImage.hidden, true);
    assert.notEqual(JSON.parse(ui.saved.get('masa-y-mana-delivery-preparation-v1')).dirty, true);
    assert.equal(ui.calls.filter((call) => call.url === '/prepare/cancel').length, 0);
    assert.equal(ui.calls.filter((call) => call.url === '/prepare/qr').length, 1);
});

test('two overlapping submissions in one tab send at most one QR request', { timeout: 2000 }, async () => {
    let finishQr;
    const delayed = new Promise((resolve) => { finishQr = resolve; });
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }), delayed], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    const first = ui.form.submit({ preventDefault() {} });
    while (!ui.calls.some((call) => call.url === '/prepare/qr')) await new Promise((resolve) => setImmediate(resolve));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.filter((call) => call.url === '/prepare/qr').length, 1);
    finishQr(ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' }));
    await first; ui.responses.push(ok({ status: 'paid' })); await ui.qrCheck.click();
});

test('a change during order creation prevents QR emission', async () => {
    let finishOrder;
    const delayed = new Promise((resolve) => { finishOrder = resolve; });
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), delayed], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    const submit = ui.form.submit({ preventDefault() {} });
    while (!ui.calls.some((call) => call.url === '/prepare/order')) await new Promise((resolve) => setImmediate(resolve));
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), { ok: false, status: 409, json: async () => ({ message: 'requires review' }) });
    ui.form.input();
    finishOrder(ok({ ready: true }));
    await submit;
    assert.equal(ui.calls.some((call) => call.url === '/prepare/qr'), false);
    assert.equal(ui.qrImage.hidden, true);
});

test('a verified paid order permits a new commercial attempt after returning to checkout', async () => {
    const paidKey = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: paidKey, paid: true, qrRequested: true, cartFingerprint: JSON.stringify([['variant', 2]]) })]]);
    const ui = setup(saved, [ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '24.00', fulfillment: 'pickup' })], true,
        { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr', fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.submit.hidden, false);
    assert.equal(ui.cleared(), 0);
    ui.form.input();
    ui.responses.push(ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,BBBB', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' }));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls[0].body.idempotency_key, paidKey);
    assert.notEqual(ui.calls[1].body.idempotency_key, paidKey);
    assert.equal(ui.calls[1].body.idempotency_key, ui.calls[2].body.idempotency_key);
    assert.equal(ui.calls[2].body.idempotency_key, ui.calls[3].body.idempotency_key);
    assert.equal(ui.qrImage.src, 'data:image/png;base64,BBBB');
});

test('a locally paid marker cannot authorize a new attempt when verification fails', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', paid: true, qrRequested: true })]]);
    const ui = setup(saved, [new Error('offline')], true, { onlineQrEnabled: 'true' });
    await new Promise((resolve) => setImmediate(resolve));
    const count = ui.calls.length;
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, count);
    assert.equal(JSON.parse(saved.get('masa-y-mana-delivery-preparation-v1')).key, 'previous-key');
});

test('a stale paid marker cannot suppress recovery and polling of a pending QR', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', paid: true, qrRequested: true })]]);
    const ui = setup(saved, [ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', expires_at: '2099-01-01T00:00:00Z', amount: '24.00', fulfillment: 'pickup', items: [] })], true,
        { onlineQrEnabled: 'true', fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(JSON.parse(saved.get('masa-y-mana-delivery-preparation-v1')).paid, false);
    assert.equal(ui.qrImage.hidden, false);
    assert.equal(ui.submit.hidden, true);
    const count = ui.calls.length;
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, count);
});

test('a paid response without its verified summary does not unlock checkout', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', qrRequested: true })]]);
    const ui = setup(saved, [ok({ status: 'paid' })], true, { onlineQrEnabled: 'true' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.notEqual(JSON.parse(saved.get('masa-y-mana-delivery-preparation-v1')).paid, true);
    assert.equal(ui.cleared(), 0);
    assert.match(ui.qrStatus.textContent, /no pagues otra vez/);
});

test('a change from another tab hides the QR and blocks further emission locally', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' })], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} }); assert.equal(ui.qrImage.hidden, false);
    ui.windowEvents.storage({ key: 'masa-y-mana-delivery-preparation-v1' });
    assert.equal(ui.qrImage.hidden, true); assert.match(ui.error.textContent, /otra pestaña/);
    const count = ui.calls.length; await ui.form.submit({ preventDefault() {} }); assert.equal(ui.calls.length, count);
});

test('expired online QR is hidden while status remains available for review', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: '2020-01-01T00:00:00Z' })], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.qrImage.hidden, true);
    assert.equal(ui.qrCheck.hidden, false);
    assert.match(ui.qrStatus.textContent, /vencido/);
    assert.equal(ui.cleared(), 0);
});

test('a displayed QR is hidden when its validity ends', async () => {
    const expiry = new Date(Date.now() + 200).toISOString();
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' }), ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '24.00', expires_at: expiry })], true);
    Object.assign(ui.form.dataset, { onlineQrEnabled: 'true', onlineOrderUrl: '/prepare/order', onlineQrUrl: '/prepare/qr' });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.qrImage.hidden, false);
    await new Promise((resolve) => setTimeout(resolve, 260));
    assert.equal(ui.qrImage.hidden, true);
    assert.equal(ui.qrCheck.hidden, false);
    assert.match(ui.qrStatus.textContent, /vencido/);
});

test('failed cancellation keeps a dirty identity for later recovery', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' })], true);
    await ui.form.submit({ preventDefault() {} });
    ui.responses.push(new Error('offline'));
    ui.form.input();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(JSON.parse(ui.saved.get('masa-y-mana-delivery-preparation-v1')).dirty, true);
    assert.match(ui.error.textContent, /No se pudo cancelar/);
});

test('only clears cart after verified success and sends no local price', async () => {
    const ui = setup();
    let resolve;
    ui.responses.push(new Promise((done) => { resolve = done; }));
    const first = ui.form.submit({ preventDefault() {} });
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.submit.disabled, true);
    assert.match(ui.submit.textContent, /Validando pedido/);
    assert.equal(ui.cleared(), 0);
    assert.equal(ui.calls[0].body.items[0].price, undefined);
    resolve(ok({ code: 'WEB-000001', subtotal: '179.00' }));
    await first;
    assert.equal(ui.cleared(), 1);
    assert.equal(ui.saved.has(key), false);
    assert.match(ui.confirmation.textContent, /WEB-000001/);
});

test('network failure retains the cart and retry identity for later recovery', async () => {
    const saved = new Map();
    const ui = setup(saved);
    ui.responses.push(new Error('offline'));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.cleared(), 0);
    assert.equal(JSON.parse(saved.get(key)).key, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    assert.doesNotMatch(saved.get(key), /Cliente|70000000/);
    const reloaded = setup(saved, [ok({ created: true, code: 'WEB-000001', subtotal: '179.00' })]);
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(reloaded.calls[0].url, '/resolve');
    assert.equal(reloaded.cleared(), 1);
    assert.equal(saved.has(key), false);
});

test('validation failure leaves cart intact and fences the key before correction', async () => {
    const ui = setup();
    ui.responses.push({ ok: false, status: 422, json: async () => ({ errors: { items: ['No disponible'] } }) });
    ui.responses.push(ok({ created: false }));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.cleared(), 0);
    assert.equal(ui.saved.has(key), false);
    assert.equal(ui.error.textContent, 'No disponible');
    ui.responses.push(ok({ code: 'WEB-000002', subtotal: '10.00' }));
    await ui.form.submit({ preventDefault() {} });
    assert.notEqual(ui.calls[0].body.idempotency_key, ui.calls[2].body.idempotency_key);
    assert.equal(ui.cleared(), 1);
});

test('failed resolution retains attempt and never sends changed contents', async () => {
    const saved = new Map();
    const ui = setup(saved);
    ui.responses.push(new Error('offline'));
    await ui.form.submit({ preventDefault() {} });
    ui.responses.push(new Error('still offline'));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, 2);
    assert.equal(ui.calls[1].url, '/resolve');
    assert.equal(ui.saved.has(key), true);
    assert.equal(ui.cleared(), 0);
});

test('changed cart resolves the uncertain key before creating a new request', async () => {
    const ui = setup();
    ui.responses.push(new Error('offline'));
    await ui.form.submit({ preventDefault() {} });
    ui.context.cart[0].quantity = 3;
    ui.responses.push(ok({ created: false }), ok({ code: 'WEB-000003', subtotal: '30.00' }));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls[1].url, '/resolve');
    assert.equal(ui.calls[2].url, '/store');
    assert.notEqual(ui.calls[0].body.idempotency_key, ui.calls[2].body.idempotency_key);
    assert.equal(ui.calls[2].body.items[0].quantity, 3);
    assert.equal(ui.cleared(), 1);
});

test('a recovered older request does not clear a changed cart', async () => {
    const ui = setup();
    ui.responses.push(new Error('offline'));
    await ui.form.submit({ preventDefault() {} });
    ui.context.cart[0].quantity = 3;
    ui.responses.push(ok({ created: true, code: 'WEB-000003', subtotal: '20.00' }));
    await ui.form.submit({ preventDefault() {} });
    assert.equal(ui.calls.length, 2);
    assert.equal(ui.cleared(), 0);
    assert.match(ui.confirmation.textContent, /WEB-000003/);
});


test('reload restores the existing QR and amount without generating again', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', qrRequested: true })]]);
    const ui = setup(saved, [ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '50.00', subtotal: '40.00', delivery_amount: '10.00', fulfillment: 'delivery', customer_name: 'Cliente', customer_phone: '70000000', delivery_address: 'Calle', delivery_reference: 'Puerta', order_number: '#000042', expires_at: '2099-01-01T00:00:00Z', items: [] })], true, { fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.qrImage.src, 'data:image/png;base64,AAAA');
    assert.equal(ui.qrImage.hidden, false);
    assert.equal(ui.download.hidden, false);
    assert.equal(ui.download.href, 'data:image/png;base64,AAAA');
    assert.equal(ui.restoredAmount.textContent, 'Bs 50.00');
    assert.equal(ui.restoredShipping.textContent, 'Bs 10.00');
    assert.equal(ui.restoredTotal.textContent, 'Bs 50.00');
    assert.equal(ui.restoredFields.customer_name.value, 'Cliente');
    assert.equal(ui.restoredFields.customer_phone.value, '70000000');
    assert.equal(ui.restoredFields.address.value, 'Calle');
    assert.equal(ui.restoredFields.reference.value, 'Puerta');
    assert.equal(ui.restoredMode.checked, true);
    assert.equal(ui.restoredDelivery.hidden, false);
    assert.deepEqual(ui.calls.map((call) => call.url), ['/qr/status']);
});


test('rate-limited status stops polling and respects Retry-After', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', qrRequested: true, qrExpires: '2099-01-01T00:00:00Z' })]]);
    const limited = { ok: false, status: 429, headers: { get: () => '1' }, json: async () => ({ message: 'Too Many Attempts' }) };
    const ui = setup(saved, [limited], true, { fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.qrCheck.disabled, true);
    assert.equal(ui.qrCheck.hidden, false);
    assert.match(ui.qrStatus.textContent, /Demasiadas consultas/);
    await ui.qrCheck.click();
    assert.equal(ui.calls.length, 1);
});


test('active bank check confirms payment without a second emission', async () => {
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'previous-key', qrRequested: true, qrExpires: '2099-01-01T00:00:00Z' })]]);
    const ui = setup(saved, [ok({ status: 'pending', qr_image: 'data:image/png;base64,AAAA', amount: '50.00', subtotal: '40.00', delivery_amount: '10.00', fulfillment: 'delivery', expires_at: '2099-01-01T00:00:00Z', items: [] })], true, { fakePolling: true, confirmationUrl: '/confirmation' });
    ui.qrCheck.dataset.verifyUrl = '/qr/verify';
    await new Promise((resolve) => setImmediate(resolve));
    // The endpoint can be discovered after initialization in this fixture.
    ui.responses.push(ok({ status: 'pending' })); await ui.poll();
    ui.responses.push(ok({ status: 'paid' }), ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '50.00', fulfillment: 'delivery' }));
    await ui.bankPoll();
    assert.deepEqual(ui.calls.map((call) => call.url), ['/qr/status', '/qr/status', '/qr/verify', '/qr/status']);
    assert.deepEqual(ui.navigations, ['/confirmation']);
});

test('new customer without cookies completes fields and selects map location during recovery without cancellation', async () => {
    let finishIdentity;
    const identityResponse = new Promise((resolve) => { finishIdentity = resolve; });
    const ui = setup(new Map(), [identityResponse], true, {
        identityRecoverUrl: '/identity',
        onlineQrEnabled: 'true',
        onlineOrderUrl: '/prepare/order',
        onlineQrUrl: '/prepare/qr',
        fakePolling: true,
    });
    assert.equal(ui.submit.disabled, true);
    await ui.form.submit({ preventDefault() {} });
    ui.restoredFields.customer_name.value = 'Ana';
    ui.form.input({ type: 'input', target: { name: 'customer_name' } });
    ui.restoredFields.address.value = 'Av. America';
    ui.form.input({ type: 'input', target: { name: 'address' } });
    ui.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    finishIdentity(ok({ found: false }));
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ui.submit.disabled, false);
    assert.equal(ui.error.hidden, true);
    assert.deepEqual(ui.calls.map((call) => call.url), ['/identity']);
    ui.responses.push(
        ok({ created: true, ready: true, subtotal: '24.00' }),
        ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,NEW', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' }),
    );
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/identity', '/prepare', '/prepare/order', '/prepare/qr']);
    assert.equal(ui.qrImage.src, 'data:image/png;base64,NEW');
});

test('consecutive purchase without local storage verifies paid order, preserves new cart, and ignores marker moves during recovery', async () => {
    const paidKey = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    let finishStatus;
    const statusResponse = new Promise((resolve) => { finishStatus = resolve; });
    const saved = new Map();
    const ui = setup(saved, [ok({ found: true, idempotency_key: paidKey, bank_review: true }), statusResponse], true, {
        identityRecoverUrl: '/identity',
        onlineQrEnabled: 'true',
        onlineOrderUrl: '/prepare/order',
        onlineQrUrl: '/prepare/qr',
        confirmationUrl: '/confirmation',
        fakePolling: true,
    });
    ui.context.cart = [{ variantUlid: 'new-pizza', quantity: 1, price: '45.00' }];
    await new Promise((resolve) => setImmediate(resolve));
    // Move map marker and autocomplete address while /qr/status is still verifying the historical paid order.
    ui.restoredFields.address.value = 'Calle Nueva 123';
    ui.form.input({ type: 'input', target: { name: 'address' } });
    ui.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    finishStatus(ok({ status: 'paid', code: 'WEB-000001', order_number: '#000042', amount: '24.00', fulfillment: 'delivery' }));
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(ui.error.hidden, true);
    assert.equal(ui.qr.hidden, true);
    assert.equal(ui.submit.hidden, false);
    assert.equal(ui.submit.disabled, false);
    assert.deepEqual(ui.navigations, []);
    assert.equal(ui.cleared(), 0);
    assert.equal(ui.context.cart[0].variantUlid, 'new-pizza');
    assert.equal(ui.calls.some((call) => call.url === '/prepare/cancel'), false);

    // Moving the marker again after recovery also never cancels the paid order.
    ui.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    assert.equal(ui.error.hidden, true);
    assert.equal(ui.calls.some((call) => call.url === '/prepare/cancel'), false);

    ui.responses.push(
        ok({ created: true, ready: true, subtotal: '45.00' }),
        ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,SECOND', amount: '45.00', expires_at: '2099-01-01T00:00:00Z' }),
    );
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/identity', '/qr/status', '/prepare', '/prepare/order', '/prepare/qr']);
    assert.notEqual(ui.calls[2].body.idempotency_key, paidKey);
    assert.equal(ui.qrImage.src, 'data:image/png;base64,SECOND');
});

test('marker movement and address autocomplete during unissued preparation recovery cancel once before unlocking checkout', async () => {
    let finishIdentity;
    const identityResponse = new Promise((resolve) => { finishIdentity = resolve; });
    const saved = new Map();
    const ui = setup(saved, [
        identityResponse,
        ok({ created: true, ready: true, total: '24.00' }),
        ok({ cancelled: true }),
    ], true, { identityRecoverUrl: '/identity' });

    // User autocompletes address and moves marker while identity recovery is still in flight.
    ui.restoredFields.address.value = 'Av. Heroinas';
    ui.form.input({ type: 'input', target: { name: 'address' } });
    ui.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    finishIdentity(ok({ found: true, idempotency_key: 'unissued-key', bank_review: false }));
    await new Promise((resolve) => setImmediate(resolve));

    assert.deepEqual(ui.calls.map((call) => call.url), ['/identity', '/prepare/resolve', '/prepare/cancel']);
    assert.equal(ui.confirmation.hidden, true);
    assert.equal(ui.error.hidden, true);
    assert.equal(saved.has('masa-y-mana-delivery-preparation-v1'), false);
    assert.equal(ui.submit.disabled, false);
});

test('automatic blur change events and modal focus transitions do not cancel an active preparation or abort QR display', async () => {
    const ui = setup(new Map(), [
        ok({ created: true, ready: true, subtotal: '24.00' }),
        ok({ ready: true }),
        ok({ status: 'pending', qr_image: 'data:image/png;base64,FOCUS', amount: '24.00', expires_at: '2099-01-01T00:00:00Z' }),
    ], true, {
        onlineQrEnabled: 'true',
        onlineOrderUrl: '/prepare/order',
        onlineQrUrl: '/prepare/qr',
        fakePolling: true,
    });
    ui.restoredFields.customer_phone.value = '71234567';
    ui.form.input({ type: 'input', target: { name: 'customer_phone' } });
    const originalFocus = ui.close.focus;
    ui.close.focus = () => {
        originalFocus.call(ui.close);
        // Simulate browser firing change on blur of the previously edited input when QR modal steals focus.
        ui.form.change({ type: 'change', target: { name: 'customer_phone' } });
    };
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/order', '/prepare/qr']);
    assert.equal(ui.error.hidden, true);
    assert.equal(ui.qrImage.hidden, false);
    assert.equal(ui.qrImage.src, 'data:image/png;base64,FOCUS');
});

test('temporary cancellation failure retries and confirms cancellation before creating a new preparation', async () => {
    const ui = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' })], true);
    await ui.form.submit({ preventDefault() {} });
    const firstKey = ui.calls[0].body.idempotency_key;

    ui.responses.push(new Error('offline'));
    ui.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(JSON.parse(ui.saved.get('masa-y-mana-delivery-preparation-v1')).dirty, true);
    assert.match(ui.error.textContent, /No se pudo cancelar/);

    // Once connection is restored, submitting cancels the dirty unissued preparation first.
    ui.responses.push(
        ok({ created: true, ready: true, subtotal: '24.00' }),
        ok({ cancelled: true }),
        ok({ created: true, ready: true, subtotal: '24.00' }),
    );
    await ui.form.submit({ preventDefault() {} });
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare', '/prepare/resolve', '/prepare/resolve', '/prepare/cancel', '/prepare']);
    assert.equal(ui.calls[3].body.idempotency_key, firstKey);
    assert.notEqual(ui.calls[4].body.idempotency_key, firstKey);
    assert.equal(ui.error.hidden, true);
});

test('404 and 409 responses never authorize a new operation and stop repeated cancellation attempts', async () => {
    const unauthorized = setup(new Map(), [{ ok: false, status: 404, json: async () => ({ message: 'Not Found' }) }], true, {
        identityRecoverUrl: '/identity',
        onlineQrEnabled: 'true',
    });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(unauthorized.error.hidden, false);
    await unauthorized.form.submit({ preventDefault() {} });
    assert.deepEqual(unauthorized.calls.map((call) => call.url), ['/identity']);

    const conflict = setup(new Map(), [ok({ created: true, ready: true, subtotal: '24.00' })], true);
    await conflict.form.submit({ preventDefault() {} });
    conflict.responses.push(
        ok({ created: true, ready: true, subtotal: '24.00' }),
        { ok: false, status: 409, json: async () => ({ message: 'El QR anterior puede seguir vigente. Contacta al restaurante para revisar el pago.' }) },
    );
    conflict.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.match(conflict.error.textContent, /revisar el pago/);
    const callCount = conflict.calls.length;
    conflict.restoredFields.customer_name.value = 'Otro';
    conflict.form.input({ type: 'input', target: { name: 'customer_name' } });
    conflict.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    await conflict.form.submit({ preventDefault() {} });
    assert.equal(conflict.calls.length, callCount);
});

test('reload recovery coordinates concurrent marker move into a single serialized cancellation and preserves pending QR snapshot restoration', async () => {
    let finishResolve, finishCancel;
    const resolveResponse = new Promise((resolve) => { finishResolve = resolve; });
    const cancelResponse = new Promise((resolve) => { finishCancel = resolve; });
    const saved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'reload-unissued-key' })]]);
    const ui = setup(saved, [resolveResponse, cancelResponse], true);

    assert.equal(ui.submit.disabled, true);
    ui.form['storefront:location-changed']({ type: 'storefront:location-changed' });
    finishResolve(ok({ created: true, ready: true, total: '24.00' }));
    await new Promise((resolve) => setImmediate(resolve));
    // Submit remains locked until cancellation confirmation completes.
    assert.equal(ui.submit.disabled, true);
    assert.equal(ui.confirmation.hidden, true);
    finishCancel(ok({ cancelled: true }));
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(ui.calls.map((call) => call.url), ['/prepare/resolve', '/prepare/cancel']);
    assert.equal(saved.has('masa-y-mana-delivery-preparation-v1'), false);
    assert.equal(ui.submit.disabled, false);

    // Pending QR reload snapshot restoration never triggers spurious cancellation on blur/change.
    const qrSaved = new Map([['masa-y-mana-delivery-preparation-v1', JSON.stringify({ key: 'reload-qr-key', qrRequested: true })]]);
    const qrUi = setup(qrSaved, [ok({
        status: 'pending',
        qr_image: 'data:image/png;base64,PENDING',
        amount: '50.00',
        subtotal: '40.00',
        delivery_amount: '10.00',
        fulfillment: 'delivery',
        customer_name: 'Cliente',
        customer_phone: '70000000',
        delivery_address: 'Calle 1',
        delivery_reference: 'Porton',
        expires_at: '2099-01-01T00:00:00Z',
        items: [],
    })], true, { fakePolling: true });
    await new Promise((resolve) => setImmediate(resolve));
    qrUi.form.change({ type: 'change', target: { name: 'customer_name' } });
    assert.equal(qrUi.error.hidden, true);
    assert.equal(qrUi.qrImage.hidden, false);
    assert.equal(qrUi.submit.hidden, true);
    assert.deepEqual(qrUi.calls.map((call) => call.url), ['/qr/status']);
});
