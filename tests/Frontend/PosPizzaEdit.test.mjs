import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function setup() {
    const source = readFileSync('resources/js/app.js', 'utf8');
    const start = source.indexOf("    form?.addEventListener('submit', async (event) => {");
    const end = source.indexOf("    composer.addEventListener('cancel'", start);
    assert.ok(start >= 0 && end > start);
    let handler;
    let resolveRequest;
    const requests = [];
    const field = { disabled: false };
    const submit = { disabled: false, textContent: '' };
    const close = { disabled: false };
    const error = { hidden: true, textContent: '', focus() { this.focused = true; } };
    const form = { action: '/order/line', elements: [field, submit], addEventListener(_name, fn) { handler = fn; } };
    const composer = { querySelectorAll() { return [close]; } };
    const rows = [{ querySelector() { return { value: 'sabor-original' }; } }];
    const window = { location: { pathname: '/order', reload() { this.reloaded = true; } } };
    const sessionStorage = { setItem() {} };
    const context = { form, composer, rows, sectionCount: 1, editing: true, processing: false, uncertain: false, submit, error, window, sessionStorage, TypeError,
        setConfigVisible() {}, FormData: class { constructor() { this.fields = ['sections', 'toppings', 'quantity']; } },
        fetch(url, options) { requests.push({ url, options }); return new Promise(resolve => { resolveRequest = resolve; }); },
        DOMParser: class { parseFromString(html) { return { querySelector(selector) { return selector === '[data-pos-edit-success]' && html === 'confirmed' ? {} : null; } }; } },
    };
    vm.runInNewContext(source.slice(start, end), context);
    return { handler, requests, field, submit, close, error, window, resolve(value) { resolveRequest(value); } };
}

test('edit blocks duplicate submission until Laravel confirms the result', async () => {
    const ui = setup();
    const event = { preventDefault() {} };
    const first = ui.handler(event);
    await ui.handler(event);
    assert.equal(ui.requests.length, 1);
    assert.deepEqual(ui.requests[0].options.body.fields, ['sections', 'toppings', 'quantity']);
    assert.equal(ui.submit.disabled, true);
    assert.equal(ui.close.disabled, true);
    ui.resolve({ ok: true, redirected: true, headers: { get() { return 'text/html'; } }, async text() { return 'confirmed'; } });
    await first;
    assert.equal(ui.window.location.reloaded, true);
    assert.equal(ui.submit.disabled, true);
});

test('validation rejection keeps the form and shows the server message', async () => {
    const ui = setup();
    const request = ui.handler({ preventDefault() {} });
    ui.resolve({ ok: false, headers: { get() { return 'application/json'; } }, async json() { return { errors: { quantity: ['Cantidad inválida'] } }; } });
    await request;
    assert.equal(ui.error.textContent, 'Cantidad inválida');
    assert.equal(ui.error.hidden, false);
    assert.equal(ui.field.disabled, false);
    assert.equal(ui.submit.disabled, false);
    assert.equal(ui.window.location.reloaded, undefined);
});
